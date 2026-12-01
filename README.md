# LibreBugBounty 2.3.0 “Officina”

**A self-hosted bug bounty workspace for reflected XSS research — an
open-source, local-first OpenBugBounty alternative.**

LibreBugBounty turns a stream of candidate URLs into a reviewable local case
file for vulnerability triage and responsible disclosure. It stores intake
durably, captures browser evidence in the background, keeps technical
observations separate from your manual decision, and exports the result when
you are ready to report it.

- **Intake:** fast URL capture with duplicate detection and background
  Chromium screenshots
- **Triage:** evidence-first review with keyboard, touch, and decision pause
- **Maintenance:** parallel automatic rechecks on a configurable cadence,
  with worker health monitoring
- **Disclosure:** searchable inventory, contact history, activity
  statistics, and evidence-ready ZIP exports

**Stack:** PHP · Symfony · SQLite · Playwright/Chromium · DDEV. Case storage
is local. Optional AI requests share selected case data with the configured
provider, and approved Gmail draft creation shares the final email with Gmail.

The application runs on your own machine and is designed for a focused,
single-user workflow. LibreBugBounty is independent of and not affiliated with
OpenBugBounty.

LibreBugBounty currently concentrates on reflected XSS triage. It does not send
disclosure emails or submit reports for you.

## What's new in Officina

Studio brings contact research, report preparation and draft review into one
workflow. Compare AI drafts, revise the selected text and optionally create a
reviewed Gmail draft. The footer links the Report, AI and Drafts workspaces and
shows what is ready to review or file.

[Release notes](.github/releases/v2.3.0.md) · [Changelog](CHANGELOG.md)

## Cribrum 2.2.0: more evidence, faster review

The focus of **2.2.0 “Cribrum”** is the local classifier. It evaluates HTTP/DOM
observations already captured by browser work, records the rulepack versions and
evidence excerpts, and separates observed behavior, suspicion and confirmation.
Local diagnostics and offline reclassification make those suggestions traceable
without another target request. Manual assessment remains authoritative.

Several claims can belong to one case. Shared badges, inventory filters, saved
views, statistics and exports carry their meaning through Review and reporting;
SQLi, LFI and RFI suggestions remain suspicions. Private HTTP artifacts stay out
of reports unless explicitly selected. See the [Cribrum user guide](USAGE.md#cribrum-claims-and-local-observations)
and the [changelog](CHANGELOG.md) for the release scope.

The redesigned Review keeps screenshots large, brings the controls together, and
preloads a configurable number of cases so you can keep reviewing while assessments
save in order. Cribrum is still improving: it can miss signals or suggest the wrong
classification. Inspect the evidence and make the final decision yourself.

## Help make Cribrum better

Found a missed diagnostic, a false positive, or a regex that handles a real-world
variant better? [Open an issue](https://github.com/grassmann-it/librebugbounty/issues)
or send a pull request. Bug reports, recognition rules, regex improvements and
small regression fixtures are welcome. Share sanitized or synthetic examples,
the expected result and what Cribrum actually reported. Start with the
[contribution guide](docs/cribrum/contributing.md); you do not need a complete
detector implementation to report a useful example.

Cribrum supports versioned, offline rule packs and registered detectors for SQL,
file-include, disclosure, reflection and WAF evidence. Start with the
[contributor guide and contracts](docs/cribrum/README.md). Candidate packs are
explicitly selected and default to shadow evaluation; report policy and
[activation](docs/cribrum/activation.md) stay separate.

## Quick start

You need [Docker](https://docs.docker.com/engine/install/),
[DDEV](https://ddev.readthedocs.io/en/stable/users/install/ddev-installation/),
and Git.

```bash
git clone https://github.com/grassmann-it/librebugbounty.git
cd librebugbounty
ddev start
ddev launch
```

`ddev start` installs the locked Composer dependencies, initializes or migrates
the SQLite schema, and starts the supervised screenshot worker. Repeated starts
preserve existing data. The database and evidence live below `storage/`, which
is ignored by Git.

DDEV keeps the Playwright services on its internal Docker network. The web
container, base recheck worker, two screenshot lanes and interactive sidecar receive the same
`PLAYWRIGHT_WORKER_TOKEN`; health is unauthenticated, while mutation requests
authenticate with that shared key. The token authorizes a service request—it is
not a user identity, worker identity, session identity or routing decision. The
checked-in token is a local development value. Worker HTTP ports are not
published to the host. Screenshot lanes use separate Xvfb desktops so parallel
automated captures cannot photograph each other.

## First use

Follow the workflow below. Each screenshot opens at full size.

### Capture URLs

**Intake** saves candidate URLs to SQLite, detects duplicates, and queues
Chromium screenshots in the background. Cases are stored before browser work
begins, and earlier evidence stays available.

<p>
  <a href="docs/screenshots/intake.png"><img src="docs/screenshots/intake.png" alt="Intake saves candidate URLs and queues their screenshots" width="680"></a>
</p>

### Review screenshots

**Review** starts with a compact queue header and a full-width screenshot.
Expand the queue to change filters, or **Details & options** for the sidebar;
both choices are remembered within the tab. Press **F** or choose **Focus
mode** for a window-filling screenshot with compact overlay controls, collapsible
details, zoom, 1:1 and pan. Website information sits above the decision keys;
image information sits with zoom controls at the bottom right. A compact menu
provides navigation and display controls: **M** opens it, **I** toggles details,
and **H** hides or shows controls to inspect covered evidence.
Choose **Vulnerable** or **Not vulnerable**, skip, open the stored PoC URL, or go
back and reset a decision. **Settings → Cases to preload** controls the number
of upcoming cards and screenshots kept ready (0–50; default 5). Each assessment
starts refilling the buffer immediately. With a next card ready, assessments save
in order in the background
while you continue reviewing. A pending count shows progress; failed saves stay
in the review queue with a recovery notice. An optional decision pause helps
prevent accidental classifications.
The 2.0.3 screenshot viewer remains primary when a readable image exists. The
embedded noVNC fallback provides a bounded 20-minute manual verification context.
**Review interactively** (German UI **Interaktiv prüfen**) is always visible,
has no detection prerequisite, and never starts on GET. Without a readable
stored image, the noVNC panel is the primary view and starts only after the
explicit click. The context is fresh and manual; saved evidence retains tri-state
protection provenance, native dialog observations and immutable capture identity.
A failed native-dialog capture temporarily pauses input while that dialog stays
open; retry the capture or explicitly dismiss it to continue. A retained image
alone does not lock input. Finalizing a capture sets `captureFinalized` and keeps
its result immutable through save retries or takeover, until save, cancel or
expiry. Save confirms the selected image rather than silently adopting a newer
dialog. Select the saved image explicitly before using it as a decision basis.
See [USAGE.md](USAGE.md#manual-review) and
[playwright-worker/README.md](playwright-worker/README.md) for takeover, expiry,
save/cancel, shortcuts and recovery behavior.

For GET cases, interactive work can save a different HTTP(S) URL on the case's
saved domain as the active PoC for future checks. The original import URL and
immutable image source remain available. Ambiguous observed URLs require a choice.
Temporarily uncheckable cases can be deferred with a reason and optional date.
One due retest returns a matching native-dialog image to Review; another failure
leaves the case deferred without changing its assessment.

<p>
  <a href="docs/screenshots/review.png"><img src="docs/screenshots/review.png" alt="Review shows the stored screenshot beside details and keyboard actions" width="680"></a>
</p>

### Manage cases

**Inventory** searches domains, titles, and URLs. Filter cases, record private
notes and completed contacts, and request rechecks or new screenshots.
Opening a case never starts browser work.

**Follow-up** (2.0.2) separates “Do not pursue” and explicit case/domain
contact/check opt-outs from the factual assessment. Manual **security.txt contact
discovery** retains sourced email and disclosure-portal suggestions; it never
sends messages. Follow-up statistics expose sample sizes and missing dates.
Optional Hunter.io Domain Search provides sourced suggestions for the case
domain. See the [contact workflow](USAGE.md#follow-up-and-contact-suggestions-202)
and [provider setup](ENRICHMENT.md).

**My views** saves named filter combinations for quick access to the current
matching cases. **Recent views** keeps the last ten applied combinations in your
browser; promote one to a saved view or clear the local history at any time.

<p>
  <a href="docs/screenshots/inventory.png"><img src="docs/screenshots/inventory.png" alt="Inventory lists cases with search, filters, and their current state" width="680"></a>
</p>

Case details keep your manual assessment separate from technical observations,
including later contradictions, inconclusive results, and errors. Earlier
images and judgments remain in the history.
[View the case-detail screenshot](docs/screenshots/finding-detail.png).

### Follow activity

**Statistics** opens with the **last three months**, through today. Follow
**Reported**, **Contacted**, and **Fixed**, or choose a week, month, year, all-time,
or custom period. Group activity by day, week, or month, then open the matching
cases from the chart or calendar.

<p>
  <a href="docs/screenshots/statistics.png"><img src="docs/screenshots/statistics.png" alt="Statistics compares reported, contacted, and fixed cases over time" width="680"></a>
</p>

### Prepare reports

**Export** creates a compact URL list, current case-state JSON, or a
self-contained ZIP report. The default is **Report with evidence**: a readable
report, structured domains and cases, and the latest stored screenshot per
case. Choose the contents and image selection before downloading; private
notes are included only when explicitly selected.

<p>
  <a href="docs/screenshots/export.png"><img src="docs/screenshots/export.png" alt="Export previews a ZIP report with selected case data and screenshots" width="680"></a>
</p>

### Choose defaults and find help

**Settings** saves your preferred inventory page size, export profile,
and report screenshot selection, alongside the intake marker, browser timeout,
and review pause. Explicit choices on the workspace pages take precedence.
The footer also offers **System status** and **About LibreBugBounty**. Status
shows recheck and screenshot worker signals, browser-service reachability, queue
counts and error links. About keeps profiles, release history and help visible.

The interface starts in English. Choose **DE** or **EN** in the header; your
browser remembers the language across pages and visits. The [user guide](USAGE.md)
covers controls, settings, and troubleshooting. The guide, installation,
backup instructions, [changelog](CHANGELOG.md), and [roadmap](ROADMAP.md) are
also available offline under **About LibreBugBounty → Documentation**.

## Upgrade an existing workspace

1. Create and verify a [complete backup](BACKUP.md) before upgrading. Keep the
   database and artifact tree from the same snapshot together.
2. Run `ddev stop` to stop the application and its background workers.
3. Update the checkout to the published release you want to use, preserving
   any local configuration changes. Release versions are listed in the
   [changelog](CHANGELOG.md).
4. If your existing installation uses custom database or artifact paths, carry
   both into `DATABASE_URL` and `EVIDENCE_STORAGE_DIR` under `web_environment` in
   `.ddev/config.yaml`, using paths inside the container. DDEV explicitly sets
   these variables there, so previous `.env` values alone no longer select your
   storage. Keep the database and artifact tree from the same workspace together.
   The backup tool needs their corresponding host paths; see
   [custom installation paths](BACKUP.md#custom-installation-paths).
5. Remove the generated `playwright-worker/node_modules/` directory, if present,
   while DDEV is stopped. The next start recreates it from the committed lockfile
   so the worker dependencies match the release's browser image. Older workers
   can leave this directory owned by root. If ordinary removal fails with a
   permission error, run `sudo rm -rf -- playwright-worker/node_modules` from
   the repository root while DDEV remains stopped.
6. Run `ddev start`. Startup installs the locked Composer and worker
   dependencies, applies pending database migrations, and starts the workers.
7. Reload open browser pages so that the PHP application, worker protocol and
   browser controls use the same release. Check that your existing cases, notes,
   assessments, and images are available.

The 2.2.0 upgrade adds the claim ledger, immutable claim revisions and private
HTTP/DOM observations (`Version20261019000000`). Existing reflected-XSS cases
receive a compatible initial claim without rewriting their assessments or images.
Classifier suggestions remain separate from manual decisions. SQLi, LFI and RFI
heuristics start as suspicion. Private observation artifacts are excluded from
reports unless explicitly selected. Keep private rulepacks with the workspace;
see [backup instructions](BACKUP.md).

The additive report migration (`Version20261022000000`) adds immutable evidence
facts and versioned report projections. It does not activate candidate detector
packs, enroll historical cases into a legacy cohort, or reclassify the inventory.
Candidate packs require explicit selection and default to shadow evaluation;
see the [activation guide](docs/cribrum/activation.md). Missing or stale report
projections remain explicit. Preview a selected case with
`php bin/console app:report:refresh --finding=CASE_ID --dry-run` before refreshing
its projection from retained local evidence.

The Review migration (`Version20261025000000`) adds case-specific finding
selections, rule-review hints and immutable decision events. Deselecting a
proposal rejects it only for the reviewed evidence. The originating rule remains
active; reviewing the hint does not change detector activation. DDEV now selects
PHP 8.4; PHP 8.3 remains the supported minimum.

Use the startup migrations to upgrade. Some tables, indexes, checks and immutable
triggers are managed directly by SQL migrations, so Doctrine's ORM schema-sync
check can report differences on a correctly migrated database. Do not apply
`doctrine:schema:update --force` to resolve those differences: its suggested SQL
can remove report tables or protections. Check the migration ledger with
`php bin/console doctrine:migrations:up-to-date` and inspect retained files with
`php bin/console app:artifacts:audit` instead.

The earlier 2.1.1 upgrade adds intake-session tracking (`Version20261018000000`), active
PoC history (`Version20261018010000`), and review deferral
(`Version20261018020000`). These migrations are additive: existing import URLs,
assessments and image sources remain intact. Customized deployments must migrate
the database and restart PHP and all Playwright workers together; the interactive
save protocol now requires the explicitly confirmed image selection. End or save
an active interactive session before stopping its worker.

An upgrade preserves the stored workspace; it does not require a database
reset. If you need to return to the earlier application version, use the
matching pre-upgrade database and artifact snapshot in a separate recovery
directory. Follow [the recovery instructions](BACKUP.md#restore-into-a-new-directory)
instead of pointing older application code at an upgraded database.

**About → Updates** shows the latest cached stable GitHub release, its release
link and the upgrade instructions. **Check now** refreshes that information;
opening About itself stays offline. The supervised DDEV update worker checks
once a day, or retries after one hour on errors. It only reads release metadata;
you apply the update using the steps above. Git installations are shown the
specific published tag to select instead of an unqualified `git pull`.

For another installation, schedule `php bin/console app:update:worker --once`
hourly, or keep `php bin/console app:update:worker` running under your process
supervisor. The shared cache enforces the daily interval and a one-minute
minimum between manual checks. Failed lookups retain the last verified release
and are shown as errors. No GitHub token or additional package is required.

### Upgrade preflight

Before changing the checkout, run the bounded permission diagnosis as the normal
workspace user (not root):

```bash
php bin/upgrade-preflight.php
```

For runtime access, also run `ddev exec php bin/upgrade-preflight.php`
while the existing environment is running, or use the equivalent application
user in a custom deployment. Host and container users can have different access.
The standalone entry point does not boot Symfony's kernel or create its cache,
so it also works when `var` is unwritable. The same command is registered as
`php bin/console app:upgrade:preflight` for an already bootable application.
The preflight performs no repair, dependency installation, Git command, network
request or write probe. It checks at most 2,000 worker dependency entries without
following symlinks, and checks `var` plus existing `var/cache` and `var/log` for directory write
and search access by the current process. It does not recursively certify the
runtime tree or test ACLs for a different user. Exit status is 0 only when all
checks are `ok`; a known blocker or an incomplete/unknown check returns 1.
Missing dependencies and absent optional cache/log directories are normal;
a missing `var` directory, symbolic runtime
paths, unreadable dependencies or a scan limit require manual verification.

If root-owned `playwright-worker/node_modules` is reported, stop DDEV/workers,
verify that you are in this workspace and follow step 5 above to remove **only
that generated dependency directory**. Do not delete worker source, lockfiles,
storage or the workspace. Ask the administrator for help if ordinary removal
fails; the preflight never invokes privileged commands.

If a `var` path is not writable/searchable, ask the administrator to verify the
actual application UID/GID, ownership, group access and ACLs for that path only.
For missing runtime directories, have the deployment create them with access for
the application user, then rerun the check under that user. Do not apply recursive
`chmod 777`, change ownership of the whole checkout, or remove runtime data as a
generic fix. A successful diagnosis is a permission check, not a complete upgrade
or backup verification; continue with the upgrade steps above.

About's update result compares the version declared by the running build with
the last validated stable release metadata. A matching version does **not** prove
an unchanged published checkout. Installation origin and local modifications
remain unverified: neither the release cache nor a release lookup supplies that
evidence. The checker runs no Git commands. Git instructions displayed on About
are manual instructions, not commands executed by the checker.

## Backup

Create and validate a private local snapshot with Python 3.11 or newer:

```bash
python3 bin/backup-local.py create
```

The command briefly pauses this project's DDEV containers, copies SQLite and
the artifact tree consistently, resumes the project, and verifies a separate
restoration. It never overwrites the live database. By default snapshots are
written to `~/.local/share/librebugbounty/backups/`.

See [backup and recovery](BACKUP.md) for verification, custom storage paths, and
restoring into a new directory without replacing existing data. A JSON or ZIP
export is a reporting format; use a backup to preserve the complete case history.

## Operating boundary

LibreBugBounty has no login or multi-user permission model. Keep it on a trusted
local machine and do not publish its web or Playwright services to the internet.
Only test systems for which you have authorization.

## Development checks

```bash
ddev exec vendor/bin/phpunit
npm --prefix playwright-worker ci --no-audit --no-fund
npm --prefix playwright-worker test
python3 -B -m unittest discover -s tests -p 'backup_local_test.py' -v
```

### Embedded noVNC runtime

The interactive-review runtime uses one shared interactive desktop and two
separate automated screenshot lanes. **Review interactively** (German UI
**Interaktiv prüfen**) is always visible and has no detection prerequisite.
Opening or refreshing a case never starts a worker. With no readable stored
image, the embedded noVNC panel is the primary surface and starts only after the
explicit click on **Start**. The manual session is a fresh context: no cookies,
profile, or target history are carried over.

The service is reachable through the private worker network and the same-origin
WebSocket route. The gateway callback on `web:8096` is internal only. The
current runtime has exercised public WSS, same-finding takeover, and native alert
capture in the built DDEV stack. Takeover retains the browser context and cached
proof. A successfully retained native dialog does not lock input. If its capture
fails, the open native dialog holds input temporarily until explicit retry or
dismissal. Once capture is finalized (`captureFinalized`), input stays locked
until save, cancel or absolute expiry; a save failure or takeover preserves that
immutable result. The saved proof keeps its
original `captureId`, `captureGeneration`, capture time and URL; the current save
authorization generation is separate and does not rewrite that immutable capture
metadata.

The absolute worker TTL is 20 minutes. Reconnect preserves the context only until
that expiry and never renews it. After expiry, revoke/cleanup states are resolved
by the worker lease recovery path, then an explicit Start creates a fresh manual
context. A busy same-finding session requires explicit takeover; a different
finding requires confirmed end+start. No live stream proves CAPTCHA clearance or
a vulnerability.

Run the bounded read-only smoke inside the private service network:

```bash
docker exec ddev-librebugbounty-playwright-interactive node vnc-runtime-smoke.cjs
```

It checks `GET /health`, authenticated `GET /vnc-control/state`, foreign-Origin
Upgrade rejection, and missing-Cookie Upgrade rejection. It starts no session,
sends no input, closes no session, and never prints tokens or cookies. Override
the private endpoint with `VNC_RUNTIME_SMOKE_BASE_URL` or
`PLAYWRIGHT_WORKER_URL`, and bound the run with
`VNC_RUNTIME_SMOKE_TIMEOUT_MS`. The command uses the existing container
environment, so no credential is typed on the command line. See [USAGE.md](USAGE.md) and
[playwright-worker/README.md](playwright-worker/README.md).

The real DDEV/WSS acceptance is separate from the read-only smoke:

```bash
node tests/browser/studio-review-novnc-live.cjs
```

Run it on the host with DDEV running and Playwright Chromium installed. It refuses
a busy interactive lease, uses only synthetic loopback targets, and cleans up its
own temporary finding. It exercises two-tab takeover, a parallel automatic
screenshot, native alert capture and explicit save without assessment. Reports
and PNGs go to `var/novnc-live-*/`. It does not establish real CAPTCHA clearance.

CI also runs a Studio browser smoke test with disposable storage and mocked
browser-health services. It covers eight preferences, DE/EN, narrow windows,
native forms without JavaScript, partial or unavailable worker states, retained
image comparison and the deduplicated error overview. Synthetic stored records
exercise diagnostics without contacting targets or queuing capture work.
With native PHP 8.3+ (including `pdo_sqlite` and `zip`), Node.js and Python 3.11+
installed, run the same smoke suite locally:

```bash
./playwright-worker/node_modules/.bin/playwright install --with-deps chromium
python3 tests/browser/run_preferences.py
```

The runner starts its own loopback server, removes its temporary database on
exit, and keeps screenshots and logs under `var/preferences-acceptance-*`.

The README screenshots are generated from a disposable synthetic database and
artifact directory. The command never reads the normal `storage/` tree:

```bash
ddev readme-screenshots
```

## Credits and license

Created by [Tom Graßmann IT+Media](https://grassmann-it.de/). OpenBugBounty:
[grassmann-it](https://www.openbugbounty.org/researchers/grassmann-it/).
Proudly vibe-coded.

LibreBugBounty is free software licensed under the
[GNU General Public License v3.0 or later](LICENSE). Copyright © 2026 Tom
Graßmann IT+Media.

### Third-Party

The self-hosted [Oxanium](public/fonts/Oxanium-OFL.txt) and
[IBM Plex Sans and IBM Plex Mono](public/fonts/IBMPlex-LICENSE.txt) fonts are
distributed under the SIL Open Font License 1.1.
