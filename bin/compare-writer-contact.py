#!/usr/bin/env python3
"""Replay Astra's R4b fixtures on b6cae80 and the working tree, offline.

Run from any directory with Composer dependencies installed. Requires Linux
Bubblewrap and PHP with the extensions required by the test suite.
An optional output filename keeps the per-case JSONL comparison.
"""

import argparse
import json
from pathlib import Path
import os
import shutil
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parents[1]
FIXTURES = ROOT / "tests/fixtures/writer-contact-comparison"
BASELINE = "b6cae80"
FIELDS = ("writer", "destination", "channel", "selected_source", "choice", "stage", "reason", "exception")


def git(*args):
    return subprocess.check_output(["git", "-C", ROOT, *args])


def replay(tree, dependencies, ini):
    test = tree / "tests/DisclosureStageQueueTest.php"
    source = test.read_text()
    marker = "    private function finding("
    assert source.count(marker) == 1
    source = source.replace(marker, (FIXTURES / "queue-tests.inc").read_text() + "\n" + marker)
    if "use PHPUnit\\Framework\\Attributes\\DataProvider;" not in source:
        raise RuntimeError("The queue test no longer imports DataProvider")
    test.write_text(source)
    fixtures = tree / "tests/fixtures/writer-contact-comparison"
    fixtures.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(FIXTURES / "pages.json", fixtures / "pages.json")
    (tree / "vendor").mkdir(exist_ok=True)

    # Mount only the checked-out code, PHP and dependencies. All tests use isolated SQLite.
    subprocess.run([
        "bwrap", "--unshare-user", "--unshare-net", "--die-with-parent", "--clearenv",
        "--ro-bind", "/usr", "/usr", "--symlink", "usr/bin", "/bin",
        "--symlink", "usr/lib", "/lib", "--symlink", "usr/lib", "/lib64",
        "--proc", "/proc", "--dev", "/dev", "--tmpfs", "/tmp", "--dir", "/home/test",
        "--setenv", "HOME", "/home/test", "--setenv", "PATH", "/usr/bin",
        "--setenv", "LANG", "C.UTF-8", "--setenv", "PHP_INI_SCAN_DIR", "",
        "--bind", tree, "/app", "--ro-bind", dependencies, "/app/vendor", "--ro-bind", ini, "/ini",
        "--chdir", "/app", "/usr/bin/php", "-c", "/ini/php.ini", "vendor/bin/phpunit",
        "--do-not-cache-result", "--filter", "testReview(?:Delta|StoredAttempts)", "tests/DisclosureStageQueueTest.php",
    ], check=True)

    results = {}
    for line in (tree / "contact-comparison.jsonl").read_text().splitlines():
        row = json.loads(line)
        if row["id"] in results:
            raise RuntimeError(f"Duplicate fixture result {row['id']}")
        results[row["id"]] = row
    return results


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path)
    args = parser.parse_args()
    dependencies = (ROOT / "vendor").resolve()
    if not (dependencies / "autoload.php").is_file():
        parser.error("Install Composer dependencies before running the comparison.")

    with tempfile.TemporaryDirectory(prefix="writer-contact-") as work:
        work = Path(work)
        baseline = work / "baseline"
        baseline.mkdir()
        # The archived baseline and the current tracked source exclude local profiles and runtime data.
        subprocess.run(["tar", "-xf", "-", "-C", baseline], input=git("archive", BASELINE), check=True)
        branch = work / "branch"
        for path in filter(None, git("ls-files", "-z").split(b"\0")):
            name = Path(os.fsdecode(path))
            source = ROOT / name
            if source.is_file():
                dest = branch / name
                dest.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(source, dest)
        ini = work / "ini"
        ini.mkdir()
        (ini / "php.ini").write_text(
            "extension=pdo_sqlite\nextension=sqlite3\nextension=intl\nextension=iconv\n"
            "extension=gd\nextension=sockets\nmemory_limit=1G\n"
        )
        sandbox_dependencies = work / "vendor"
        shutil.copytree(dependencies, sandbox_dependencies)
        before = replay(baseline, sandbox_dependencies, ini)
        after = replay(branch, sandbox_dependencies, ini)

    if set(before) != set(after) or len(before) != 107:
        raise RuntimeError("Expected results for the same 107 fixtures from both runs")
    rows = [{"case": name, BASELINE: old, "branch": after[name]} for name, old in before.items()]
    if args.output:
        args.output.write_text("".join(json.dumps(row, ensure_ascii=False) + "\n" for row in rows))
    changed = [row for row in rows if any(row[BASELINE][key] != row["branch"][key] for key in FIELDS)]
    looser = sum(row["branch"]["writer"] > row[BASELINE]["writer"] for row in rows)
    for row in changed:
        print(f"{row['case']}: " + ", ".join(
            f"{key}: {row[BASELINE][key]!r} -> {row['branch'][key]!r}"
            for key in FIELDS if row[BASELINE][key] != row["branch"][key]
        ))
    print(f"{len(rows)} fixtures: writer jobs {sum(x['writer'] for x in before.values())} -> "
          f"{sum(x['writer'] for x in after.values())}, {len(changed)} changed, {looser} looser.")
    return bool(changed)


if __name__ == "__main__":
    raise SystemExit(main())
