# Publishing LibreBugBounty v2.2.1

Use tag `v2.2.1`, title **Cribrum - v2.2.1**, and the body in
[`v2.2.1.md`](v2.2.1.md). Keep the release name first in the GitHub title.

## Before publication

Confirm that the release commit contains the intended changes and that the
working tree is clean. Keep private architecture notes, databases, artifacts,
and local test or demo files outside Git. Check the application and worker
versions, changelog, upgrade guide, and release notes together.

Verify CI for the publishing commit and review the scoped local checks against
isolated fixtures. Check Intake capture and session recovery, Review decisions
and deferrals, and Studio navigation on desktop and mobile. Test an isolated
upgrade from v2.2.0 with existing cases, including the transition to the new
PHP session directory. Verify that case URLs, assessments and evidence remain
available after PHP and the Playwright workers restart.

The [v2.2.0 validation record](../../docs/releases/v2.2.0-validation.md)
documents the earlier classifier acceptance. Record current checks and
upgrade results separately from historical acceptance.

## Prepare without publishing

Commit and push the reviewed preparation branch, then create an unpublished draft
targeting its exact commit. Check for an existing draft first; edit it rather than
creating duplicate release records. Do not create or push the tag at this stage.

```bash
gh release create v2.2.1 \
  --draft \
  --target "$(git rev-parse HEAD)" \
  --title 'Cribrum - v2.2.1' \
  --notes-file .github/releases/v2.2.1.md
```

Use an `(unreleased)` changelog marker during preparation. At final
publication, record the actual publication date, update the verification notes,
and verify CI for the resulting release commit. If that differs from the draft's
target, update the draft target explicitly before publication.

## Publish the approved commit

Run these steps from the approved release commit after its branch has been
reviewed and pushed, and confirm that GitHub CI passed for that exact commit.
Install GitHub CLI and authenticate it with access to this repository. Creating
the tag and GitHub release publishes that commit. Substitute the full SHA from
the release approval for `APPROVED_RELEASE_SHA` and use the reviewed notes file.

```bash
release_sha=APPROVED_RELEASE_SHA
git tag -a v2.2.1 "$release_sha" -m 'Cribrum - v2.2.1'
git push origin v2.2.1
gh release edit v2.2.1 \
  --draft=false \
  --verify-tag \
  --latest \
  --target "$release_sha" \
  --title 'Cribrum - v2.2.1' \
  --notes-file .github/releases/v2.2.1.md
```

Once published, check the release title, notes, source archives, and links to
the tagged documentation. Record the publication date in the changelog for
future releases; preparation alone does not establish that date.
