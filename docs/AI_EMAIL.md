# Prepare an email and save a Gmail draft

Development workflow on `feat/2.3.0`.

## From a reviewed case to an email

1. Mark a confirmed finding for contact during review or in its contact record. Open **AI → Overview** (`/ai`) to resume a recent case or open the contact board to select several cases. When sharing cases with an external reporting ledger, select the IDs reserved for this workflow.
2. Open the case's **Contact research** assistant. Start with `security.txt`. You can authorize a fallback for an empty result at the same time. OpenAI Web Search looks for the operator's published contact on the official site. Hunter.io offers domain-search suggestions with provenance and confidence where available. Each candidate shows the source type and link. Hunter results distinguish inferred and published addresses and show the provider’s job title and department when available. Select the address or reporting form based on that evidence. Looking at stored suggestions uses the local database.
3. Choose the writing language, Writer and optional Reviewer. Check the model and price estimate, then choose a writing profile if you want to include one. The board shows background jobs and provides batch actions and saved rules. For a research batch, select up to 25 reviewed cases and choose security.txt with web search as the fallback. The confirmation lists the domains, model and maximum number of searches. Assigned provider models, tariffs and budget determine which paid actions are available.
4. Open the finished text in the case, read the review, and edit the subject and body. Copy the result for a reporting form, download it, or explicitly save a Gmail draft for an email recipient. The recipient and report facts stay tied to the case as it was reviewed.

**Known limitation.** The salutation can shorten a published name at an abbreviation that looks like a legal form. For example, `Wolkenverein AG 60plus e.V.` can appear as `Wolkenverein AG` in the salutation.

## Research and model setup

Under **AI → Roles & models**, assign models to Writer or Reviewer. Their model-specific system instructions are editable. **AI → Connections** manages provider credentials. The background contact worker uses the saved OpenAI connection for a domain-limited web search and a separate Hunter.io connection for domain lookups. The wizard shows which sources are configured and lets you browse stored results before authorizing another lookup. The web worker sends only the hostname to the Responses API, allows one search and up to 900 output tokens, and checks up to two cited pages on the official domain. A contact form or address must appear on the cited page before it becomes a suggestion.

## Subscriptions, account limits and CLI usage

Open **AI → Usage & plans** (`/ai/usage`). For a saved Synthetic, Step Plan, custom HTTP or manual CLI connection, select an imported model and confirm that your subscription covers it with paid overage disabled. You can also reach the model from Roles & models. Changing the API key clears its subscription confirmations. The writer and reviewer can use covered models at a zero additional USD budget. Each external job still uses the normal data-sharing approval. A saved token tariff can supply a comparison price.

**Fetch quota** retrieves a timestamped observation using the saved account. Synthetic and Z.ai Coding report their own windows and units. The Step Plan balance stays unknown. An exhausted provider can rate-limit requests. The account's balance and the CLI-wide daily totals have separate scopes. [Synthetic quotas](https://dev.synthetic.new/docs/synthetic/quotas) · [Z.ai Coding Plan FAQ](https://docs.z.ai/devpack/faq)

Import a single CLI's daily JSON report in the browser or pipe it to the console on the host:

```sh
ccusage codex daily --json --offline | docker exec -i ddev-librebugbounty-web php bin/console app:ai:import-ccusage codex
```

For a local wrapper that provides `--raw`, run `ccusage --raw codex daily --json --offline`. Use the same CLI profile name on subsequent imports. Import shared session directories once. The database stores calendar dates, source, aggregate tokens and optional comparison USD. [ccusage JSON format](https://ccusage.com/guide/json-output)

## What goes to OpenAI

The JSON preview shows the language, output schema and eligible case fields.
By default those fields include the hostname and selected report components with
their certainty. **Reduce context** omits those fields. Previewing or downloading
the JSON is local and keeps profile text on the server.

The application does not automatically include the current case's recipient,
original PoC URL, stored screenshots, raw response bodies, internal case IDs or
private report-gen files in model input. For a selected profile, the direct API
request can include filtered writing directions, style excerpts and up to three
case-matched phrasing examples per field. The application inserts the original
PoC, factual paragraphs and fixed blocks locally. The model supplies the subject, opening and closing. Unsupported,
missing or stale report projections cannot be used; changing the case or contact
after preview requires another preview.

Read the whole result before using it. Schema and local checks do not establish
that generated prose is factually correct. Preparing a draft is not a review
receipt or evidence of a sent report.

## Manage writing profiles and example emails

Open **AI → Writing profiles** (`/settings/ai`) to create a named profile. **With examples** adds filtered style excerpts. **Structure prompt only** uses the writing instructions and fixed block slots. The editor estimates style input tokens for both modes. **Writing profile limits** sets the installation-wide limits for instructions, example count and example length. The defaults are 4,000 characters, four examples and 10,000 characters per example.

The local database shares profiles and the default selection across browsers and background workflows. Upgrading retains existing profiles, versions and pending imports. An existing installation default takes precedence. If the installation still uses its initial fallback, the first matching legacy cookie on the writing profiles or email preparation page can supply the default.

Under **Import writing profile**, upload or paste one JSON object or a list of profile objects. The original format uses `name`, optional `instructions` and an `examples` array of objects with `name` and `text`. Extended profiles accept `modus` (`examples` or `structure`), optional Boolean `compactContext`, and `bausteine` with `name`, `text` and `position` (`opening` or `closing`). A map of block names to text also works. With a map, `intro` goes before the technical details and other blocks follow the closing. The application replaces `{betreiber}`, `{domain}` and `{fund}` with values from the case. When there is no verified operator name, `{betreiber}` uses the affected host.

Review the profiles in the import preview, then confirm. Use **Preview generic profile** to install the included generic seed and **Export writing profile as JSON** to download the selected profile. The CLI accepts the same format and limits.

```sh
php bin/console app:ai:import-writing-profile < style.json
```

When a profile matches an earlier import, the preview shows its saved revision and archive status. For queued Writer and Reviewer jobs, the style picker lists profile names. Submitting a selection binds the job to the profile's current revision and its server-side projection. Changes to that revision or projection invalidate the queued grant.

Choose a profile in the email editor before previewing or generating. Its name
and version identify the instructions and examples in the request. A profile
can be selected as the default for newly opened editors. Already prepared text
keeps its original profile binding; changing the default does not retarget it.

Profiles guide the AI-written subject, opening and closing. They do not change
case findings, certainty, technical paragraphs or the exact original PoC. Example
emails illustrate style; their facts and recipients are not facts about the
current case. The application's fixed writing rules and output validation still
apply. Manual drafting uses the local starting text rather than running these
instructions.

Edits create a new revision. Concurrent edits are rejected while preserving the
submitted form for correction. Archiving removes a profile from new selections
without deleting its history. A changed or archived profile makes an earlier
request preview stale; review a new preview before generating again. Existing
Gmail receipts remain tied to the profile used for their reviewed message.

### Legacy template copy

Stored jobs created before `emailTemplateCopyV2` can recover their original
wording from the ignored file `storage/private-style/legacy-template-sentences.json`.
Use the JSON shape `{"<id>": {"<language>": "<exact UTF-8 text>"}}`. Each digest
covers the decoded UTF-8 bytes, including punctuation and whitespace. A missing
or mismatched entry falls back to neutral copy. Jobs with `emailTemplateCopyV2`
use the current template copy.

| ID | Language | SHA-256 |
| --- | --- | --- |
| `operator_forwarding` | `de` | `9a0c102b7206486dbb44682f29e84c2c0468326f03ee91e5c1bdc479dd65dd12` |
| `operator_forwarding` | `en` | `dc69f27b463deb90ea142c2f6f309405b9b7f48b42a7f3753b0a70c7cca1f894` |
| `xss_cause_path` | `de` | `bfc43e098a1ea7f9cd3f9be8f4efe34d47318730a8f7e4a2846564ee25c5de25` |
| `xss_cause_path_plural` | `de` | `ca371dbbfd1877909bab951af20b4ca86d818da6abde67cef77c68f516393a1c` |
| `xss_cause_path_plural` | `en` | `6ffeda93370b9b63a4fa77151475b7e8aee11513b9a95e4a23b318d91d3fe36d` |
| `bsi_securitytxt_guide` | `de` | `8a74bd6e93cfcad2feb2ef4edb3c06e7870664657968c560aee0cabe8ae2d7be` |

### Check local style before committing

From the worktree, run `php bin/check-private-style.php` to scan tracked files for
word sequences shared with local `storage/private-style/*.json` profiles. A match
of eight or more successive words fails the check and reports the tracked path
and starting line. The check ignores case and treats URLs as boundaries. It
exits silently when there are no local profile JSONs. Use `--profiles=/path/to/private-style`
if the worktree uses profiles kept elsewhere.

For an optional local `pre-commit` hook, use the following body in your existing
Git hooks directory. `--staged` checks the Git index, including new files staged
for the commit. Add `--profiles=…` if the worktree keeps its profiles elsewhere.

```sh
#!/bin/sh
exec php bin/check-private-style.php --staged
```

Profiles and their historical example texts are private application data in the
SQLite database and therefore included in the normal database backup. Archive
is not erasure. Keep backups private too. The connection panel displays the
configured provider and model; API keys remain server configuration.

## Server configuration

Set `OPENAI_API_KEY` in the application's server environment or its ignored
`.env.local` file. Use a project key for the API organization that should pay for
requests. Never put the key in browser JavaScript or commit it.

The default model is `gpt-6.2-sol` with medium reasoning. The backend uses
Symfony HttpClient to call the Responses API directly; no SDK or curl subprocess
is required in the web request. The API key stays server-side. Without a key,
local preview, request export and **Start without AI** remain available. The
Gmail connector does not require an OpenAI key.

Optional server settings are `OPENAI_EMAIL_MODEL` (`gpt-6.2-sol` or
`gpt-6.2-astra`) and `OPENAI_EMAIL_REASONING` (`low`, `medium`, `high`, `xhigh` or
`max`, subject to model/account support). Leave medium enabled for the initial
integration; a larger reasoning budget can take longer. These are deployment
settings, not values submitted by the browser.

Requests have a bounded timeout and no automatic retry. If a response is lost,
the provider may already have processed and billed the request; a manual retry
can incur another charge. API failures leave the existing text available for
editing. `store: false` disables response storage through the Responses API; it
does not itself establish an organization's Zero Data Retention eligibility.
See [OpenAI data controls](https://developers.openai.com/api/docs/guides/your-data).

## Direct curl request

Download the request JSON from the preview and review it. With `OPENAI_API_KEY`
already set in your shell, run:

```sh
curl --fail-with-body --silent --show-error \
  --connect-timeout 10 --max-time 120 \
  --url https://api.openai.com/v1/responses \
  --header 'Content-Type: application/json' \
  --header "Authorization: Bearer $OPENAI_API_KEY" \
  --data-binary @openai-email-request.json \
  --output response.json
```

This command makes a real, billable API request. `response.json` is a provider
response, not the finished email: the application normally validates it, checks
that the case is still current and adds the local factual sections and PoC.
There is no response-import workflow in this first version. Do not treat a raw
curl response as a reviewed report.

The request format follows the official [Responses text-generation
guide](https://developers.openai.com/api/docs/guides/text) and [Structured
Outputs guide](https://developers.openai.com/api/docs/guides/structured-outputs).
Refusals, incomplete responses and API errors still require separate handling.

## API credits

Eligible ChatGPT Pro and Business subscriptions can activate API credits for a
linked API organization. Responses usage can draw on those credits. Availability,
expiry and the current balance belong to that organization; this application
does not claim to know them. Check the official [API credits
guide](https://developers.openai.com/api/docs/guides/chatgpt-api-credits) and your
API billing settings. If purchased credits remain after free credits run out,
requests can continue against the purchased balance.

## Save the edited text as a Gmail draft

Review the final recipient, subject, message and optional local signature, then
select the review checkbox and choose **Save as Gmail draft**. Editing the text
clears that checkbox. Gmail receives the final edited message, including the
original PoC and signature; those fields are still excluded from OpenAI input.

The server rechecks the current case and selected email route. It reserves a
durable attempt before contacting the Gmail adapter. The adapter creates the
draft and reads that same draft back to verify its recipient, subject, complete
text and draft status. A create response alone is not a verified success.

An ambiguous result keeps the attempt locked. Check its existing receipt instead
of creating another draft. Reconciliation reads a known draft ID; it never
guesses that a timeout means no draft was created. A proven rejection before any
Gmail write can permit an explicit new attempt after its cause is fixed. If the
case changes while Gmail is creating the draft, the result can exist remotely
and be marked stale locally. It is not silently deleted or recreated.

This protects attempts made through this connector, including concurrent tabs
and lost replies. It is not a full reconciliation of every message, draft or
external reporting tool in your mailbox. You can edit drafts in Gmail or use
the staged replacement workflow for a newly reviewed version. The connector
only prepares drafts. Sending happens in Gmail.

### Replace a staged Gmail draft

Preview the new writing round with
`app:disclosure:retry --reason=replace_draft --host=example.org --dry-run`.
Run the same command without `--dry-run` and confirm to supersede the old
writing round. Repeat `--host` to include more lead hosts. A completed stage 5
run with a verified draft and no local sent receipt returns to stage 3. The
new version waits at stage 4 with `replace_ready` after approval.

`app:stages:gmail-replace --host=example.org --dry-run` shows the existing
draft ID, review availability and whether the approved content differs from
the recorded draft. Run without `--dry-run` and confirm, or use `--yes`.
Use `--max=N` to limit the number of replacements. The bridge checks the
existing draft and its thread, updates the draft in place, and verifies the
resulting message before the run returns to stage 5. Gmail HTTP 405 or 501
returns `update_unsupported` and preserves the original draft. An open
delete-and-create journal from an older release returns
`legacy_replacement_pending` and requires operator review.

A conclusive refusal before a mutation clears the app's `replaceRequest`.
For `already_sent`, preview `app:stages:close-sent-replacement` with the
exact host and run ID. Use `--confirm-sent` if the send is independently
confirmed and a local Sent record is available. A pending replacement requires
`--confirm-sent`. The record must identify the original attempt or match its
recipient and subject through tracking or a Sent import after draft creation.
A recipient and subject match is refused with `sent_evidence_ambiguous` if any
other case has the same pair, including closed, reported, or bundled cases.
Apply with `--yes`, the same confirmation flag,
`--revision`, `--draft-id`, `--message-id` for the original draft message, and
`--sent-message-id` when the preview returns a `sent_message_id`. The command
rechecks the evidence under the replacement worker's lock and returns
`replacement_in_flight` while the worker holds it. Tracking evidence closes
the run as `draft_sent`. A matching Sent import records `operator_contacted`.

`app:stages:gmail-reconcile` reports `unchanged` when readback matches the
bound original message and its content. A completed previous replacement
can only be adopted when its journal matches the current attempt, source
draft and message, and audited target content and fingerprint.

The bridge ledger keeps the old draft and message IDs, content and replacement
time. Draft checks suppress deletion feedback while the new version is
being prepared, and receipt sync ignores observations of the old draft after
the verified replacement.

The bridge uses the existing report-gen authorization. Draft updates and
deletes accept `gmail.compose`. Checking for a sent message requires
`threads.get` read access, such as `gmail.readonly` or `gmail.metadata`
alongside `gmail.compose`, or `gmail.modify` on its own.
[Draft update](https://developers.google.com/workspace/gmail/api/reference/rest/v1/users.drafts/update) ·
[Draft delete](https://developers.google.com/workspace/gmail/api/reference/rest/v1/users.drafts/delete) ·
[Thread read](https://developers.google.com/workspace/gmail/api/reference/rest/v1/users.threads/get)

`app:stages:gmail-text-edit` previews exact whitelisted removals from verified
drafts and applies them with `--yes`. Bridge 1.5.0 creates and verifies a separate
draft before re-reading the original. It compares the original Gmail message ID
and SHA-256 of the full raw MIME, including the body, immediately before deletion.
On a detected change, it keeps the original and records the new draft as an
additional draft in its private journal. A Gmail save can still land between
the final read and the delete because Gmail takes a draft ID with no revision
precondition. [Draft delete](https://developers.google.com/workspace/gmail/api/reference/rest/v1/users.drafts/delete)

If the bridge stops between deletion and the journal commit, rerun the same
selection and sentence options with `--yes`. The bridge checks for the original
and verifies the journaled replacement again. When the original is absent and
the replacement verifies, the bridge completes the local receipt. Dry runs
leave the journal untouched.

### Reconcile a staged Gmail deletion

For a confirmed internal deletion whose app update was interrupted, run:

```sh
php bin/console app:stages:gmail-reconcile --deletion --host=example.org --run-id=RUN_UUID --dry-run
php bin/console app:stages:gmail-reconcile --deletion --host=example.org --run-id=RUN_UUID --yes
```

The preview reads the bridge ledger for the bound attempt and reports
`ledger_state`, `stage_reason`, and the proposed `action`. On apply,
`complete_internal_deletion` records the existing `deleted_internal` receipt
and allocates a new Gmail attempt ID. It uses the pending delete target, or
`review_decision` if there is no pending target. For a pending deletion, apply
checks Gmail and records any matching send. If the draft is missing and the
journal has no dispatch entry or send evidence, apply reports
`delete_tracking_unresolved`. Once you have verified the draft was deleted,
confirm the exact Gmail draft ID:

```sh
php bin/console app:stages:gmail-reconcile --deletion --host=example.org --run-id=RUN_UUID --confirm-deleted=DRAFT_ID
```

If the deletion is already recorded and the run has a fresh Gmail attempt,
reconciliation reports `unchanged` with a message confirming that the run can
continue through the normal workflow.

When the run is `draft_removed` and the ledger is `verified`,
`restore_verified_draft` offers to restore the filed run. Apply performs a
readback and restores the run only if the draft, message ID and content
still match. If the draft is missing, the command reports `draft_missing`
and the run stays parked. `gmail-delete` prints a result or reason for each
requested host, including hosts skipped after a rate limit.

### Host bridge

The optional host adapter in `bin/gmail-draft-bridge.py` reuses an existing
`report_gen` installation and its OAuth client. It exposes a small local Unix
socket, not an internet port. In DDEV the socket is accessible through the
existing project mount; Google credentials and the Python environment remain
on the host. The bridge and web process must use the same Unix user. Its socket
directory and private receipts are owner-only. No new OAuth token store is
created by this integration.

Set `EMAIL_GMAIL_SOCKET` to the socket path as seen by the PHP process and
`EMAIL_GMAIL_ACCOUNT` to the expected Gmail account. Run the database migration
for durable attempt receipts before enabling the connector. The adapter's
`--help` lists its configured host paths and launch options. Do not expose its
socket or receipt directory through the document root. The existing report-gen
authentication client is responsible for refreshing its token.

For a host checkout at `/absolute/path/to/librebugbounty`, an example launch is:

```sh
/absolute/path/to/report-gen/.venv/bin/python -B \
  /absolute/path/to/librebugbounty/bin/gmail-draft-bridge.py \
  --socket /absolute/path/to/librebugbounty/var/gmail-bridge/bridge.sock \
  --report-gen-root /absolute/path/to/report-gen \
  --account operator@example.invalid \
  --receipt-dir /absolute/path/to/librebugbounty/storage/gmail-drafts
```

Replace all paths and the account with your existing installation. For DDEV,
the corresponding application settings are:

```dotenv
EMAIL_GMAIL_SOCKET=/var/www/html/var/gmail-bridge/bridge.sock
EMAIL_GMAIL_ACCOUNT=operator@example.invalid
```

Run `ddev exec php bin/console doctrine:migrations:migrate --no-interaction`
before enabling the connector. A user service can supervise the launch command
with `UMask=0077` and `Restart=on-failure`. Run it as the project owner, not root;
it checks the connecting process's Unix identity. Starting the service creates
local storage but makes no Google request. Stop the service before replacing
its storage or authentication installation.

The socket is replaceable runtime state. The host database
`storage/gmail-drafts/gmail-drafts.sqlite3` is persistent private data: it
contains submitted message text and remote IDs needed to prevent duplicate
attempts. Do not clear it as a cache. The application database separately keeps
attempt receipts without the message body. The [backup tool](../BACKUP.md)
automatically includes the host database at this default path; use
`--gmail-receipts /absolute/path/to/gmail-drafts.sqlite3` for a custom location.
Keep the bridge and other host writers stopped during backup and recovery.
Restore writes the host database beside `database.sqlite` in a new directory;
it does not switch the running bridge. Restoring an old snapshot does not undo
newer Gmail operations, so reconcile intervening operations before creating
more drafts.

The report Watch worker checks locally verified drafts and imports receipt
metadata at the Gmail interval under **Settings → Report** (30 minutes by
default). Deploy the database migration, the host bridge and the Watch worker
together. Restart the bridge after updating its script.

```sh
systemctl --user restart librebugbounty-gmail-drafts.service
```

#### Rolling out an in-place replacement release

1. Enter maintenance and pause **web writers, CLI writers and Watch
   workers** before inspecting outstanding work. Block web ingress, including
   direct access to the app backend, and drain active PHP requests. Record
   a timestamped 503 or connection refusal from the usual web entry point
   and the stopped PHP service or drained request count. Stop the DDEV
   project or the deployment's Watch supervisors and suppress automatic
   restart. Record the stopped services or containers and the absence of
   `app:ai-round:work --watch` in each execution environment, including
   workers with `--only=stages`, `gmail` or `gmail-receipts`. Suspend
   scheduled jobs, external writers sharing this bridge, and manual CLI
   access. Record the disabled schedulers or access gate, the operator
   responsible for the CLI freeze, and the absence of ongoing stage or
   Gmail CLI operations. Use `ddev describe` for the stopped project,
   `supervisorctl status` for stopped supervised workers, and
   `pgrep -f '[p]hp .*bin/console (app:stages:|app:gmail:|app:ai-round:work)'`
   in each running execution environment to check for remaining CLI
   processes. Disable the automatic Gmail mutation setting only as an
   additional control since it still permits manual operations. Keep
   the maintenance gates in place until the final check.
2. Inventory open intents and journals using read-only SQLite access.
   Substitute the live app database and the bridge's actual ledger paths on
   the deployment host. Record IDs, phases and outcomes in the maintenance
   log. Keep message content and credentials out of the log.

   ```sh
   sqlite3 -readonly "$app_db" <<'SQL'
   SELECT id, stage, state, reason,
          COALESCE(json_extract(details,'$.gmailAttemptId'),id) AS attempt_id,
          json_extract(details,'$.replaceOf.draftId') AS draft_id,
          json_extract(details,'$.replaceOf.messageId') AS message_id,
          json_extract(details,'$.replaceRequest.reviewHash') AS review_hash,
          json_extract(details,'$.replaceRequest.contentSha256') AS target_hash,
          json_extract(details,'$.deleteRequest.to') AS delete_target
   FROM disclosure_stage_run
   WHERE json_type(details,'$.replaceRequest') IS NOT NULL
      OR json_type(details,'$.deleteRequest') IS NOT NULL;
   SQL
   sqlite3 -readonly "$bridge_ledger" <<'SQL'
   SELECT attempt_id, phase, old_draft_id, old_content_sha256,
          content_sha256, draft_id, message_id
   FROM gmail_replacement WHERE phase <> 'done';
   SQL
   ```
3. Resolve each intent against the same attempt, source draft/message and
   target hash. For app markers with no open journal, check matching
   completed entries and the bound original. Record a disposition for each
   marker, such as a confirmed pre-mutation refusal, a completed replacement
   awaiting app binding, or confirmed send evidence. Clear an old app marker
   only with evidence that authorizes that exact marker and a revision
   check. Preserve and escalate ambiguous cases. For an open in-place
   journal, establish the current draft and the recorded update outcome
   before any replay. Quarantine legacy `deleting`, `deleted`, `creating`
   or `created` entries for manual review. A legacy fallback may have
   removed the original. Keep its journal and ledger intact, and establish
   which drafts exist before deciding how to close the case. Record pending
   deletions for ledger reconciliation. Keep the corresponding writers
   paused until each open item has a safe disposition.
4. With the pause still verified, deploy the bridge first and restart
   `librebugbounty-gmail-drafts.service`. Check the service's actual
   `ExecStart` script path and process start time. Match its SHA-256 to
   `git show RELEASE:bin/gmail-draft-bridge.py | sha256sum`. Record the new
   PID and confirm that the same PID listens on the socket mounted at
   `EMAIL_GMAIL_SOCKET` in PHP. Confirm that the receipt directory still
   resolves to the same ledger file and compare its device and inode
   before and after the change. The old and new scripts both advertise
   `1.5.0`, so use the script hash for version evidence.
5. Switch the app and Watch worker to the same release while keeping
   external traffic, interactive execution and schedulers gated. Check the
   deployed app revision, worker configuration and bridge PID, socket and
   ledger again. Use the deletion reconcile dry run for the recorded
   mismatches, then apply the approved outcomes. Release web, CLI and Watch
   gates only after the versions match and the listed cases are resolved or
   isolated. For rollback, re-establish the same three-way pause and repeat
   the compatibility checks before reopening. Keep replacement writers
   paused if the rollback bridge still has the old delete-and-create path.

The bridge imports metadata from its local SQLite ledger, legacy Gmail
receipt JSON in the receipt and helper directories, and R_GEN receipt JSON
under the configured R_GEN installation's `cases/` directory. An existing
sent receipt with recipient and send-time evidence is enough to record
contact. A draft receipt alone does not change contact status.

Enable **Sync the Sent folder** to check additional historic receipts against
Gmail. The existing Gmail authorization needs read access. This check uses
the draft or Gmail message IDs from local receipts and exact RFC Message-ID
searches for known LBB or R_GEN markers. It requests header metadata and
exposes only IDs, recipient domains, markers and send times alongside the
local case references. The regular LBB draft check also reads metadata in
the matched thread to detect replies. The bridge has no send operation.
**Status** shows the last draft check, the latest receipt sync counts and the
reported bridge version.

Reports and replies show up under **Report** on the case. The **Follow-up
reminders** tab under **Report** lists deleted drafts and due unanswered
reports. The worker confirms that an outbound report still has no matching
reply at or after its follow-up deadline before listing it. Older missing
drafts may remain unresolved when their known message ID provides no evidence
and their original draft has no LBB Message-ID.

## Deploying with supervised workers

For an in-place DDEV deployment, make a [backup](../BACKUP.md), update the code
and any locked dependencies, run `ddev exec php bin/console doctrine:migrations:migrate --no-interaction`,
then run `ddev exec php bin/console cache:clear` in the workers' application environment.
The report, update, screenshot and recheck workers check the migration ledger
before taking another task. They finish work in progress and exit successfully
when the checkout or compiled container changes. DDEV generates `autorestart=true`
for all six `web_extra_daemons`, so Supervisor starts fresh processes on exit.

The report worker runs with `APP_DEBUG=0`. Without debug, Symfony never checks
whether a compiled container is still fresh, and `cache:clear` above only
rebuilds the debug container. The kernel therefore keys the build directory of
non-debug `dev` processes by the code generation (commit, newest migration,
Composer state): `var/cache/dev/nodebug-<generation>/`. A worker that restarts
after a commit compiles a matching container itself, even before `cache:clear`
has run. For uncommitted code changes, also run
`ddev exec env APP_DEBUG=0 php bin/console cache:clear`.

DDEV fixes `startsecs=3` and `startretries=15` in the generated Supervisor
programs; `web_extra_daemons` cannot change them. Each daemon command therefore
restarts a failing worker itself every 30 seconds instead of exiting quickly,
so a boot error no longer leaves the program in `FATAL`. Apply changes to
`.ddev/config.yaml` with `ddev restart`. If a program is still `FATAL` or
`STOPPED` from an older configuration, run
`ddev exec supervisorctl restart 'webextradaemons:*'`.

For the first deployment of this behavior, wait for the old workers to be idle,
then run `ddev exec supervisorctl restart 'webextradaemons:*'`. The same command
is a manual fallback. `/status` shows the worker start times and code status
alongside the migration count. Search `ddev logs -s web` for the error reference
shown in the application.

### SQLite WAL and backups

SQLite file databases use WAL by default. If WAL activation fails, the
application logs the failure and keeps the current journal mode.
`SQLITE_BUSY_TIMEOUT_MS` controls how long each connection waits for a lock
(default 10000 ms, clamped to 1000–60000 ms).
Search the web and worker logs for `SQLITE_BUSY` to count lock failures.

Keep the `-wal` and `-shm` files with the database in any raw filesystem backup.
Continue to use `sqlite3 .backup` for SQLite snapshots. It includes committed WAL
changes in the snapshot, so the snapshot itself needs no sidecar files.

To revert to the rollback journal, stop workers and other database users,
set `SQLITE_WAL_ENABLED=0` in their application environment, then run
`PRAGMA journal_mode=DELETE;` in `sqlite3` before restarting them.

## Skills and MCP

The application follows the operator lookup, writing and review sequence of the report-gen skill. The private import lets an operator bring in redacted excerpts from their own examples. Existing cases, evidence and recipient decisions remain in LibreBugBounty. The [architecture proposal](design/2.3.0-ai-email-and-mcp.md) covers a future MCP interface.

### Staged disclosure and REPORT-GEN claims

The existing `app:ai-round:work --watch` worker also processes disclosure stages.
DDEV assigns the `stages` queue to `ai-flow-worker-1`. Stage polling allows three
transitions per round by default. Set `stages.steps_per_round=10` for the prior default.

The AI watch worker backs off between idle rounds from 2 seconds up to 10 seconds,
with jitter, and returns to 2 seconds after work. Its heartbeat runs at intervals of
at least 60 seconds, with a randomized first signal. At worker startup,
`worker.report.legacy_poll=1` selects the fixed 2-second polling interval and
`worker.report.legacy_heartbeat=1` selects the 15-second heartbeat with an immediate
first signal.
The default rules after human confirmation stop at review for .de, .at, .ch,
.nl, .be, .lu, .dk, .se, .no, .fi and .is. Other endings stop at research.
Drafts for .de, .at and .ch use German and all other endings use English. Gmail
uses batch mode. The migration seeds empty installations and upgrades the
original DACH defaults when the complete rule set is still unchanged.

While R_GEN is paused, LBB uses its own claims, checks historical R_GEN contact
evidence and holds the shared Gmail lock for each creation and readback.
The pilot selects the newest cases within its regional and SQL targets.
Use `app:disclosure:pilot --since=YYYY-MM-DD` or `--max-age-days=N` to adjust
the default 30-day window. The preview reports older groups used to fill a
shortfall and operators excluded because of prior reports. Stages 2 and 5
also check prior contact by operator and registrable domain. To override
this gate, open the individual case's **Report** tab.

A stage run is `stale` when the report basis of one of its cases changed. A
later manual confirmation of a case that was already machine-confirmed and
eligible does not count: it only records the human decision, and the run adopts
the new basis. `app:disclosure:retry --reason=stale` previews blocked pilot runs
with a budget whose cases are still eligible and open for first contact. After
confirmation (default: no) it re-bases them on the recomputed basis and resumes
them at their stage with the same target and budget. A draft written for the
old basis is retired and written again; bundles whose operator evidence changed
keep their hold.
`--dry-run` only lists the runs. A second call finds nothing left to requeue.

To refresh a web lookup for a run waiting on `contact_choice_no_evidence`, use
`app:disclosure:retry --reason=research_again --host=example.org --refresh-web`.
Repeat `--host` to include several hosts. If a run already had a `research_again`
retry, add `--allow-repeat`. The `refresh_web` history entry records the previous
web lookup ID. If research still needs a web search after rereading the site's
own pages, it makes a new request on the current route. A lookup for the same
host and route completed by another worker after approval can satisfy the refresh.
Use `--dry-run` to preview the selection or `--web-microusd` to raise the web
allowance before retrying. Budget checks, cooldowns and the domain's four reserved
lookup credits still apply.
