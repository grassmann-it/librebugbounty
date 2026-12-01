#!/usr/bin/env python3
"""Prove a v2.2.1 -> exact candidate upgrade in disposable DDEV.

Run the harness from the candidate repository. In a separate clone containing
both revisions, check out --base-commit and add only .ddev/config.local.yaml
with the unique --project-name. Reports must live outside that checkout.
Both versions run in the same disposable project. Old containers stop before
checkout changes. The harness submits only synthetic local targets and restores
the pre-upgrade backup to a new directory.
"""

import argparse
import io
import json
import re
import shutil
import sqlite3
import sys
import unittest
from collections import Counter
from contextlib import closing, redirect_stderr, redirect_stdout
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch

from n01_ddev_acceptance import Acceptance


LEDGER = "doctrine_migration_versions"
LEDGER_QUERY = f"SELECT * FROM {LEDGER} ORDER BY version"
START_TAG = "v2.2.1"
REQUIRED_FIXTURE_TABLES = ("domain", "finding", "evidence", "finding_assessment", "screenshot_job")
CRIBRUM_TABLES = ("http_observation", "finding_claim", "finding_claim_revision")


def migration_versions(paths):
    return {
        "DoctrineMigrations\\" + match.group(1)
        for path in paths
        if (match := re.fullmatch(r"migrations/(Version[0-9]{14})\.php", path))
    }


def migration_plan(base_paths, target_paths):
    base = migration_versions(base_paths)
    return base, migration_versions(target_paths) - base


def assert_migration_ledger(before, after, expected):
    wanted = Counter(row["version"] for row in before)
    if already_executed := wanted.keys() & expected:
        raise AssertionError(f"Planned migrations were already recorded: {sorted(already_executed)}")
    wanted.update(expected)
    actual = Counter(row["version"] for row in after)
    if wanted != actual:
        raise AssertionError(f"Migration ledger differs from plan. "
                             f"Missing: {dict(wanted - actual)}. Extra: {dict(actual - wanted)}.")
    after_by_version = {row["version"]: row for row in after}
    for row in before:
        if after_by_version[row["version"]] != row:
            raise AssertionError(f"Previous migration record changed: {row['version']}")
    for version in sorted(expected):
        if not after_by_version[version]["executed_at"]:
            raise AssertionError(f"Migration has no execution timestamp: {version}")


def installation_profiles(rows, _before):
    return [{**{column: value for column, value in row.items() if column != "owner_key"},
             "reference_owner_key": row["owner_key"]} for row in rows]


def installation_default(rows, before):
    installation = next((row for row in before.get("email_writing_workspace", ())
                         if row["owner_key"] == "installation"), None)
    if installation is None:
        # When the workspace migration is itself pending, it seeds this choice
        # from the same settings row before the installation-wide migration.
        return rows
    return [{**row, "default_profile_id": installation["default_profile_id"],
             "default_revision": installation["default_revision"]} for row in rows]


def consumed_imports(rows, _before):
    return [{**row, "claimed": 1} for row in rows]


def workflow_defaults(rows, _before):
    # Only the complete, untouched four-rule seed may be rewritten.
    prefix = "e45b0e97-a721-4f32-"
    seed = [
        {"id": f"{prefix}8dbb-{number:012d}", "revision": f"{prefix}8dbc-{number:012d}",
         "name": f"stages.seed.{tld or 'other'}", "priority": number, "enabled": 1, "tld": tld,
         "target_stage": 4 if tld else 1, "gmail_mode": "batch", "component": "",
         "trigger": "auto", "action": "security", "profile": "", "language": "",
         "catalog": "", "live": 0, "estimate": 0, "label": "", "hunter_credits": None,
         "web_microusd": None}
        for number, tld in [(10, "de"), (20, "at"), (30, "ch"), (40, "")]
    ]
    by_id = {row["id"]: row for row in rows}
    if len(rows) != len(seed) or any(
        rule["id"] not in by_id or any(by_id[rule["id"]].get(key) != value for key, value in rule.items())
        for rule in seed
    ):
        return rows
    return [{**row, "revision": row["revision"].replace(f"{prefix}8dbc-", f"{prefix}8dbd-", 1),
             "priority": row["priority"] if row["tld"] else 130,
             "language": "de" if row["tld"] else "en"} for row in rows]


def stage_budget_ids(rows, _before):
    with closing(sqlite3.connect(":memory:")) as connection:
        return [{**row, "details": connection.execute(
            "SELECT json_set(?, '$.budgetId', ?)", (row["details"], row["id"])
        ).fetchone()[0]} for row in rows]


# Only migrations that rewrite original row values or rename original columns
# need entries. Each projection describes the expected row after that migration,
# and the full projected row is still checked. These tables were introduced
# after v2.2.1, so the entries apply only to start refs that already have them.
LEGACY_TRANSFORMATIONS = {
    "email_writing_profile": ("Version20261125120808", installation_profiles),
    "email_writing_profile_settings": ("Version20261125120808", installation_default),
    "email_writing_import": ("Version20261125120808", consumed_imports),
    "contact_workflow_rule": ("Version20261126173600", workflow_defaults),
    "disclosure_stage_run": ("Version20261126173700", stage_budget_ids),
}


class UpgradeAcceptance(Acceptance):
    def __init__(self, args):
        super().__init__(args)
        base_ref = f"refs/tags/{START_TAG}" if args.base_commit == START_TAG else args.base_commit
        self.base_commit = self.resolve_commit(self.checkout, base_ref)
        target_repo = self.checkout if args.expected_commit else Path(__file__).resolve().parents[1]
        self.target_commit = self.resolve_commit(target_repo, args.expected_commit or "HEAD")
        if target_repo != self.checkout:
            self.resolve_commit(self.checkout, self.target_commit)
        self.expected_commit = self.base_commit
        self.report.update({"mode": "upgrade", "baseCommit": self.base_commit,
                            "candidateCommit": self.target_commit})
        self.historical_var_workaround = args.historical_var_workaround

    def resolve_commit(self, repository, ref):
        return self.run("git", "-C", str(repository), "rev-parse", "--verify", "--end-of-options", ref + "^{commit}")

    def committed_version(self, commit):
        return json.loads(self.run("git", "show", f"{commit}:playwright-worker/package.json"))["version"]

    def migration_paths(self, commit):
        return self.run("git", "ls-tree", "-r", "--name-only", commit, "--", "migrations/").splitlines()

    def plan_upgrade(self):
        self.check(self.base_commit != self.target_commit, "Start and target resolve to distinct commits")
        command = ("git", "merge-base", "--is-ancestor", self.base_commit, self.target_commit)
        output = self.run(*command, required=False)
        exit_code = self.report["commands"][-1]["exitCode"]
        if exit_code == 1:
            warning = "Start commit is not an ancestor of the target; using their committed migration file lists."
            self.report.setdefault("warnings", []).append(warning)
            print(f"Warning: {warning}", file=sys.stderr, flush=True)
        elif exit_code != 0:
            raise RuntimeError(f"Command failed: {command!r}\n{output}")
        return migration_plan(self.migration_paths(self.base_commit), self.migration_paths(self.target_commit))

    def artifact_hashes(self, root=None):
        root = root if root is not None else self.checkout / "storage/artifacts"
        return {str(path.relative_to(root)): self.sha(path)
                for path in root.rglob("*") if path.is_file()}

    def remove_worker_dependencies(self):
        modules = self.checkout / "playwright-worker/node_modules"
        if modules.exists():
            # Older releases install these as container root. Remove the
            # generated tree through an equally privileged, networkless helper
            # mounted ONLY to this guarded disposable checkout.
            self.run("docker", "run", "--rm", "--network", "none", "--mount",
                     "type=bind,src=" + str(self.checkout) + ",dst=/acceptance", "--entrypoint", "node",
                     "mcr.microsoft.com/playwright:v1.61.1-jammy", "-e",
                     "require('node:fs').rmSync('/acceptance/playwright-worker/node_modules', {recursive:true, force:true})")
        self.check(not modules.exists(), "Stopped upgrade removes only its generated worker dependencies, including legacy root-owned files")

    def preserves_legacy(self, before, expected_migrations):
        after = self.snapshot()
        for table, rows in before.items():
            self.check(table in after, f"Upgrade retains legacy table {table}")
            if not rows:
                continue
            message = f"Upgrade preserves all {len(rows)} existing rows and values in {table}"
            if table in LEGACY_TRANSFORMATIONS:
                version, transform = LEGACY_TRANSFORMATIONS[table]
                if f"DoctrineMigrations\\{version}" in expected_migrations:
                    rows = transform(rows, before)
                    message = f"Upgrade retains all {len(rows)} rows in {table} with the expected {version} changes"
            columns = tuple(rows[0])
            # Compare original columns (or their explicitly migrated names) by
            # name, with multiplicity, while allowing added columns and rows.
            original_rows = Counter(tuple(row[column] for column in columns) for row in rows)
            upgraded_rows = Counter(tuple(row[column] for column in columns)
                                    for row in after[table] if all(column in row for column in columns))
            self.check(original_rows <= upgraded_rows, message)

    def pre_upgrade_backup(self):
        destination = self.output / "pre-upgrade-backups"
        self.run("python3", "bin/backup-local.py", "create", "--offline", "--project", self.name,
                 "--destination", str(destination))
        snapshots = [path for path in destination.iterdir() if not path.name.endswith(".incomplete")]
        self.check(len(snapshots) == 1, "Stopped start release produces one complete pre-upgrade backup")
        backup = snapshots[0]
        self.run("python3", "bin/backup-local.py", "verify", str(backup))
        self.report["preUpgradeBackup"] = str(backup)
        return backup

    def restore_pre_upgrade(self, backup, before, hashes):
        restored = self.output / "restored-pre-upgrade"
        self.run("python3", "bin/backup-local.py", "restore", str(backup), str(restored))
        manifest = json.loads((restored / "manifest.json").read_text())
        self.check(manifest["references"]["missing"] == 0, "Restored pre-upgrade data has no missing artifact references")
        database = (restored / "database.sqlite").as_uri() + "?mode=ro"
        with closing(sqlite3.connect(database, uri=True)) as connection:
            connection.row_factory = sqlite3.Row
            restored_snapshot = self.snapshot(lambda sql: [dict(row) for row in connection.execute(sql)])
        self.check(restored_snapshot.keys() == before.keys(), "Restored pre-upgrade database has exactly the start tables")
        for table, rows in before.items():
            self.check(restored_snapshot[table] == rows, f"Restored pre-upgrade database matches {table} exactly")
        self.check(self.artifact_hashes(restored / "artifacts") == hashes,
                   "Restored pre-upgrade artifact filenames and bytes match the start release")
        self.report["rollback"] = {"restoredPath": str(restored), "applicationCommit": self.base_commit}

    def execute(self):
        self.guard()
        try:
            base_migrations, expected = self.plan_upgrade()
            base_version = self.committed_version(self.base_commit)
            target_version = self.committed_version(self.target_commit)
            self.report.update({"baseVersion": base_version, "candidateVersion": target_version})
            self.report["expectedMigrations"] = sorted(expected)
            self.check(True, f"Target adds {len(expected)} migration files relative to the start release")
            if self.historical_var_workaround:
                self.check(base_version == "2.1.1", "Historical var workaround requires a 2.1.1 start release")
                (self.checkout / "var").mkdir(mode=0o755)
                self.report["historicalWorkaround"] = "Precreate empty var as normal host/web UID solely for the published 2.1.1 cold-install ownership race; sources remain byte-identical."
            self.started = True
            self.ddev("start")
            self.runtime()
            self.check(self.report["applicationVersions"][-1] == base_version, f"Upgrade begins on the running {base_version} application")
            self.check(not self.rows("SELECT * FROM finding"), "Start release uses an empty isolated database")
            address = self.ip()
            self.fixture_start(address)
            ids = self.capture_round(address, f"legacy-{base_version}")
            detail_path = f"/findings/{ids[0]}"
            note = "Upgrade acceptance: private note with umlaut ä and <literal> markup."
            self.submit_detail_form(address, ids[0], f"{detail_path}/notes", {"notes": note})
            evidence_id = self.rows("SELECT id FROM evidence WHERE finding_id=?", (ids[0],))[0]["id"]
            self.submit_detail_form(address, ids[0], f"{detail_path}/assessment",
                                    {"assessment": "confirmed", "evidence_id": evidence_id})
            self.check(self.rows("SELECT private_notes FROM finding WHERE id=?", (ids[0],))[0]["private_notes"] == note,
                       "Start release persisted the synthetic private note exactly")
            assessment = self.rows("SELECT * FROM finding_assessment WHERE finding_id=?", (ids[0],))
            self.check(len(assessment) == 1 and assessment[0]["assessment"] == "confirmed"
                       and assessment[0]["evidence_id"] == evidence_id,
                       "Start release persisted a real manual assessment linked to screenshot evidence")
            self.fixture_stop()
            self.ddev("stop")
            running = self.run("docker", "ps", "--quiet", "--filter", "label=com.ddev.site-name=" + self.name)
            self.check(not running, "Old isolated web and background workers stop before switching source")
            before = self.snapshot()
            hashes = self.artifact_hashes()
            fixture_tables = (*REQUIRED_FIXTURE_TABLES, *(table for table in CRIBRUM_TABLES if table in before))
            for table in fixture_tables:
                self.check(bool(before.get(table)), f"Pre-upgrade fixture populated {table}")
            assert_migration_ledger([], before[LEDGER], base_migrations)
            self.check(True, "Start release ledger contains each committed start migration exactly once")
            self.report["legacySnapshot"] = before
            self.report["legacyArtifactSha256"] = hashes
            (self.output / "legacy-snapshot.json").write_text(json.dumps(before, indent=2))
            backup = self.pre_upgrade_backup()
            self.run("git", "checkout", "--detach", self.target_commit)
            self.check(self.run("git", "rev-parse", "HEAD") == self.target_commit,
                       "Upgrade uses the exact committed release candidate")
            # The documented stopped-upgrade procedure recreates Node dependencies
            # from the candidate lockfile. No dependency or data overlays are copied.
            self.remove_worker_dependencies()
            self.report["locks"] = {path: self.sha(self.checkout / path)
                                    for path in self.report["locks"]}
            self.ddev("start")
            self.runtime()
            self.check(self.report["applicationVersions"][-1] == target_version, f"Upgrade runs the prepared {target_version} candidate")
            upgraded_migrations = self.rows(LEDGER_QUERY)
            self.report["upgradedMigrations"] = upgraded_migrations
            assert_migration_ledger(before[LEDGER], upgraded_migrations, expected)
            self.check(True, f"Each of the {len(expected)} expected migrations is recorded as executed exactly once")
            self.preserves_legacy(before, expected)
            self.check(self.artifact_hashes() == hashes, "Upgrade preserves every legacy artifact filename and byte")
            address = self.ip()
            self.ddev("exec", "--service", "playwright", "node", "/var/www/html/tests/browser/n01-ddev.cjs",
                      f"http://{address}", "/var/www/html/storage/test/n01-report/browser", "upgraded-legacy", *ids)
            self.check(True, "Candidate displays pre-upgrade images in real detail and Review pages")
            self.ddev("exec", "php", "bin/console", "app:artifacts:audit")
            self.check(True, "Upgraded real artifacts pass the read-only consistency audit")
            self.restore_pre_upgrade(backup, before, hashes)
            # Also prove fresh work on the migrated database while retaining the
            # existing historical assessment and its evidence reference.
            self.fixture_start(address)
            candidate_ids = self.capture_round(address, f"candidate-{target_version}")
            self.recovery_round(address, candidate_ids[1])
            self.fixture_stop()
            before_restart = self.snapshot()
            final_hashes = self.artifact_hashes()
            self.ddev("restart")
            self.runtime()
            self.check(self.rows(LEDGER_QUERY) == upgraded_migrations, "Candidate restart leaves the migration ledger unchanged")
            self.check(self.snapshot() == before_restart, "Candidate restart preserves the upgraded database exactly")
            self.check(self.artifact_hashes() == final_hashes, "Candidate restart preserves upgraded and new artifact bytes")
            self.backup_round()
            self.run("git", "diff", "--quiet", "HEAD")
            self.check(True, "Upgrade leaves all versioned candidate source unchanged")
            self.report["result"] = "passed"
        except BaseException as error:
            self.report["result"] = "failed"
            self.report["failure"] = repr(error)
            raise
        finally:
            self.fixture_stop()
            browser_reports = self.checkout / "storage/test/n01-report/browser"
            if browser_reports.exists():
                shutil.copytree(browser_reports, self.output / "browser", dirs_exist_ok=True)
            if self.started:
                for service in ("web", *self.WORKER_SERVICES):
                    self.ddev("logs", "--service", service, required=False)
                (self.output / "report.json").write_text(json.dumps(self.report, indent=2))
                self.ddev("delete", "--omit-snapshot", "--yes", "--clean-containers=false", self.name, required=False)
            (self.output / "report.json").write_text(json.dumps(self.report, indent=2))


def parse_args(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--checkout", required=True)
    parser.add_argument("--project-name", required=True)
    parser.add_argument("--base-commit", default=START_TAG,
                        help="Start ref in the disposable checkout (default: v2.2.1)")
    parser.add_argument("--expected-commit",
                        help="Target ref in the disposable checkout (default: HEAD of the harness repository)")
    parser.add_argument("--report-dir", required=True)
    parser.add_argument("--historical-var-workaround", action="store_true",
                        help="Precreate empty user-owned var only for genuine published 2.1.1 (never a candidate install)")
    return parser.parse_args(argv)


class UpgradePlanningTest(unittest.TestCase):
    def test_revision_arguments_default_and_override(self):
        required = ["--checkout", "/checkout", "--report-dir", "/report", "--project-name", "librebugbounty-n01-test"]
        defaults = parse_args(required)
        explicit = parse_args([*required, "--base-commit", "v2.1.1", "--expected-commit", "v2.3.0"])
        self.assertEqual((defaults.base_commit, defaults.expected_commit), ("v2.2.1", None))
        self.assertEqual((explicit.base_commit, explicit.expected_commit), ("v2.1.1", "v2.3.0"))

    def test_plan_includes_migrations_older_than_latest_start_version(self):
        last_start = "migrations/Version20261129160700.php"
        base, expected = migration_plan([last_start], [
            "migrations/Version20261124010000.php",
            last_start,
            "migrations/Version20261130180000.php",
            "migrations/README.md",
            "migrations/Version20261130000000.php.bak",
            "tests/Version20261130000000.php",
        ])
        self.assertEqual(base, {r"DoctrineMigrations\Version20261129160700"})
        self.assertEqual(expected, {
            r"DoctrineMigrations\Version20261124010000",
            r"DoctrineMigrations\Version20261130180000",
        })

    def test_non_ancestor_warns_and_plans_from_both_trees(self):
        args = parse_args(["--checkout", ".", "--report-dir", "/report", "--project-name", "librebugbounty-n01-test",
                           "--expected-commit", "candidate"])
        start = "migrations/Version20261129160700.php"
        added = "migrations/Version20261124010000.php"
        with patch.object(UpgradeAcceptance, "resolve_commit", side_effect=["start", "target"]) as resolve:
            acceptance = UpgradeAcceptance(args)
        resolve.assert_any_call(acceptance.checkout, "refs/tags/v2.2.1")
        acceptance.report["commands"].append({"exitCode": 1})
        stderr = io.StringIO()
        with (patch.object(acceptance, "run") as run,
              patch.object(acceptance, "migration_paths", side_effect=[[start], [added, start]]) as paths,
              redirect_stdout(io.StringIO()), redirect_stderr(stderr)):
            self.assertEqual(acceptance.plan_upgrade(), migration_plan([start], [added, start]))
        run.assert_called_once_with("git", "merge-base", "--is-ancestor", "start", "target", required=False)
        self.assertEqual([call.args for call in paths.call_args_list], [("start",), ("target",)])
        self.assertIn("Warning:", stderr.getvalue())
        self.assertIn("not an ancestor", acceptance.report["warnings"][0])

    def test_ledger_requires_one_execution_per_expected_version(self):
        legacy = {"version": r"DoctrineMigrations\Version20261129160700", "executed_at": "2026-11-29"}
        new = {"version": r"DoctrineMigrations\Version20261124010000", "executed_at": "2026-12-01"}
        expected = {new["version"]}
        assert_migration_ledger([legacy], [new, legacy], expected)
        invalid_ledgers = {
            "missing": [legacy],
            "duplicate": [new, legacy, new],
            "unexpected": [new, legacy, {"version": "another migration", "executed_at": "2026-12-01"}],
            "unexecuted": [legacy, {**new, "executed_at": None}],
            "rewritten history": [new, {**legacy, "executed_at": new["executed_at"]}],
        }
        for scenario, ledger in invalid_ledgers.items():
            with self.subTest(scenario=scenario), self.assertRaises(AssertionError):
                assert_migration_ledger([legacy], ledger, expected)


class UpgradePreservationTest(unittest.TestCase):
    def setUp(self):
        args = parse_args(["--checkout", ".", "--report-dir", "/report", "--project-name", "librebugbounty-n01-test",
                           "--expected-commit", "candidate"])
        with patch.object(UpgradeAcceptance, "resolve_commit", side_effect=["start", "target"]):
            self.acceptance = UpgradeAcceptance(args)

    def preserve(self, before, after, expected_migrations=()):
        with patch.object(self.acceptance, "snapshot", return_value=after), redirect_stdout(io.StringIO()):
            self.acceptance.preserves_legacy(before, expected_migrations)

    def test_all_tables_and_duplicate_rows_are_checked(self):
        history = {"snapshot_json": "original"}
        contract = {"source_instance_id": "original"}
        before = {"finding_report_revision": [history, history], "report_source_contract": [contract],
                  "empty_table": []}
        after = {**before, "finding_report_revision": [{**history, "new_column": 1}, history,
                                                       {"snapshot_json": "new"}], "new_table": []}
        self.preserve(before, after)
        for table, rows in (("finding_report_revision", [history]),
                            ("report_source_contract", [{"source_instance_id": "rewritten"}]),
                            ("empty_table", None)):
            changed = after.copy()
            if rows is None:
                del changed[table]
            else:
                changed[table] = rows
            with self.subTest(table=table), self.assertRaisesRegex(AssertionError, table):
                self.preserve(before, changed)

    def test_allowlisted_change_requires_the_migration_and_preserves_other_values(self):
        before = {"email_writing_profile": [{"id": "profile", "owner_key": "owner", "current_revision": 2}]}
        after = {"email_writing_profile": [{"reference_owner_key": "owner", "id": "profile", "current_revision": 2}]}
        planned = {r"DoctrineMigrations\Version20261125120808"}
        self.preserve(before, after, planned)
        with self.assertRaisesRegex(AssertionError, "email_writing_profile"):
            self.preserve(before, after)
        after["email_writing_profile"][0]["current_revision"] = 3
        with self.assertRaisesRegex(AssertionError, "email_writing_profile"):
            self.preserve(before, after, planned)

    def test_restore_compares_all_snapshot_tables_with_the_same_heartbeat_filter(self):
        before = {"finding_report_revision": [{"snapshot_json": "original"}],
                  "empty_table": [], "setting": [{"id": "language", "value": "de"}]}
        with TemporaryDirectory() as directory:
            self.acceptance.output = Path(directory)
            restored = self.acceptance.output / "restored-pre-upgrade"
            restored.mkdir()
            (restored / "manifest.json").write_text('{"references": {"missing": 0}}')
            with closing(sqlite3.connect(restored / "database.sqlite")) as db:
                db.executescript("""
                    CREATE TABLE finding_report_revision (snapshot_json TEXT);
                    INSERT INTO finding_report_revision VALUES ('original');
                    CREATE TABLE empty_table (id INTEGER);
                    CREATE TABLE setting (id TEXT, value TEXT);
                    INSERT INTO setting VALUES ('language', 'de'), ('worker.heartbeat.test', 'runtime');
                """)
                with patch.object(self.acceptance, "run"), redirect_stdout(io.StringIO()):
                    self.acceptance.restore_pre_upgrade(Path("backup"), before, {})
                    db.execute("DELETE FROM finding_report_revision")
                    db.commit()
                    with self.assertRaisesRegex(AssertionError, "finding_report_revision"):
                        self.acceptance.restore_pre_upgrade(Path("backup"), before, {})


if __name__ == "__main__":
    UpgradeAcceptance(parse_args()).execute()
