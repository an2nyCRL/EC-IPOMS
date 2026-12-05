# Direct cancellation repair verification

19 November 2026 (Asia/Manila) — cumulative repair revision 3.

## Executed checks

| Area | Result | Evidence and execution scope |
| --- | --- | --- |
| Direct cancellation service | 13/13 passed | `backend-results.json`; PHP 8.4.27, native PDO SQLite and intl on isolated fixtures. |
| Existing tablet PIN/access suite | 31/31 passed | `terminal-results.json`; actual application services with fixture factors and isolated SQLite. Its cancellation case now uses the direct contract. |
| Complete v0.6.2 application JavaScript | 10/10 passed | `ui-v062-results.json`; jsdom, synthetic API replies, actual DOM events and form submissions. |
| Compatible patched v0.6.1 JavaScript | 10/10 passed | `ui-v061-results.json`; the same UI checks on the generated older-runtime patch. |
| Original revision 2 installer | 24/24 passed before the revision 3 folder fix | `installer-results.json`; native PHP source fixtures and shell orchestration with mock Docker. This full run predates the folder identity refinement. |
| Revision 3 folder and mount identity guards | 73/73 passed | `path-identity-results.json`; actual extracted guard functions and the mount predicate in native bash/dash with filesystem fixtures and stubbed Docker identity reads. |
| Caddy configuration | 2/2 passed | `caddy-results.json`; native Caddy 2.11.9, remote configuration validation and LAN configuration parsing. |
| Syntax and code review | Passed | PHP lint on Pos, repair helper and changed PHP tests; Node syntax validation; shell syntax validation. Two independent reviews found no material issue in the final source/installer. |
| Static layout inspection | Completed | `layout-results.json`; actual form DOM/CSS rendered at 390px and 800px. Both source versions were inspected, with all fields and buttons visible. |

## What the service tests establish

Both operational profiles cancel directly, including an installer-created `demoowner` signed in through the normal account service and a valid terminal PIN session produced by the actual enrollment/email-proof/unlock services. Email proof and owner factors in terminal fixtures are synthetic; no real email or hardware ceremony occurred.

A legacy closed-day unpaid order can be cancelled without reopening its day. Full fixture-table comparisons preserve order items, financial/payment/ledger records, invoice snapshots, report snapshots, inventory, existing approvals and dining data. Only the selected order state/version and the audit chain/event change.

Checks reject paid orders, inconsistent pending orders that already have payments, service-linked orders, stale versions, invalid access, missing reasons and unconfirmed requests. Repeated cancellation cannot append a second event. An injected audit write failure rolls back the cancellation. Governed order editing and ordinary payment still enforce their existing day rules.

## What the UI tests establish

Opening the direct cancellation form makes no write. Lead, Owner, demo owner and PIN scope send exactly `{id, version, confirm:true, reason}` to `/api/orders/cancel`, without approval, password or hardware-verification calls.

The form validates a nonblank reason and explicit confirmation. Keep order closes it without changing data. A stale response is shown without an automatic retry; an interrupted response is reconciled on explicit retry before another mutation. In-flight duplicate submissions are suppressed. Paid orders do not offer cancellation. Review/Execute on historical cancellation proposals opens the direct form with current order data.

These are jsdom behavior tests and static WeasyPrint layout previews. They are not native-browser, physical-device, keyboard/focus, real-network or touch tests.

## Revision 3 folder identity correction

The user’s diagnostic showed an exact revision 2 installer, matching Compose project/service/retained volumes and network, but different capitalization in historical working-directory labels: `Documents` for the app/proxy and `documents` for the database/tunnel bootstrap paths. The old text comparison rejected those labels before any source patching.

Revision 3 uses absolute, existing paths and the shell `-ef` filesystem-identity comparison. It retains the same service-specific root/bootstrap allowance. The proxy mount still must be read-only, and its Source must resolve to the same regular configuration file. No project, service, container, volume, source-hash, runtime-profile or database check is removed.

The 73 focused checks exercise the actual extracted wrapper functions and the exact post-recreation mount predicate under native bash and dash. Fixtures accept same-inode aliases and reject genuinely separate case-distinct directories, wrong service folders, relative/missing paths, wrong project/service/container identity/state, writable mounts, different config files and direct symlink files. Linux directory symlinks simulate equivalent spellings; this is not native macOS/APFS execution. Docker identity reads are stubbed. See `folder-identity-change.diff` for the complete change.

The revised wrapper passed shell syntax checking and independent review. The POS, UI, PHP patch helper and upgrade helper are byte-identical to revision 2, so their existing test evidence remains applicable. The prior 24-case full installer result is retained as revision 2 evidence; it is not represented as a complete rerun of revision 3. Native Mac execution remains the user’s `--check` and apply commands.

## What the installer tests establish

Native fixture edits cover original v0.6.1/v0.6.2 live source, cumulative installation over the first repair, v0.6.2 host changes, idempotent retry, backups/permissions, unknown source, linked source and conflicting backups. All source targets are checked before publication.

Mock Docker scenarios cover check/apply/LAN modes, unknown live code, origin/configuration mismatch, wrong folder, legitimate bootstrap-created database/tunnel folder labels, image mismatch, Caddy validation failure, missing asset-check tooling, private-profile checks, live-patch/reload/proxy failures, serving the old asset and an unexpectedly changed database container. The final wrapper recreates only the proxy and checks retained app/database/tunnel identities, private profile fingerprints and the served JavaScript hash.

Native Caddy validates/parses the supplied configuration without testing a live proxy or public endpoint. Compose/Apache operations in the installer tests are mocked.

## Source and traceability

The installer patches only `app/Modules/Pos.php`, `public/assets/app.js` and the host-only `deploy/upgrade/host-files.php`. It does not change Factors or Governance. See `source-change.diff` and `source-sha256.json` for the exact changes and tested outputs.

The cancellation policy deliberately supersedes the earlier independent-approval requirement. The direct permission, preserved audit trail and test mapping are documented in `docs/PENDING_ORDER_UPGRADE_FIX.md`. The old `tests/pending-cancellation-hotfix.php` entry point forwards to the new direct cancellation suite so an installation that received repair 1 does not keep the superseded execution contract.

## Reproducing the checks

Run `php tests/direct-cancellation.php` and `php tests/terminal-access.php` with the project's required PHP extensions and test dependencies. The UI test is `node tests/ui/direct-cancellation.cjs` with jsdom installed, or `ECIPOMS_JSDOM_MODULE` set to its module path. Use `ECIPOMS_SOURCE` to test a compatible patched source tree.

The focused path suite is `python3 tests/pending-path-identity.py` and requires bash, dash, and a case-sensitive fixture filesystem.

The installer fixture suite is `python3 tests/pending-hotfix-installer.py`; it needs PHP 8.4 via `ECIPOMS_PHP`, and clean prior-source folders supplied as `ECIPOMS_PRIOR_V061` and `ECIPOMS_PRIOR_V062`. It supplies its own fake Docker executable. Do not interpret its output as real Docker deployment evidence.

## Checks remaining on the hosting laptop

The repair's actual `--check` and apply commands must pass on the existing Mac installation. Then confirm the visible Cancel order action and the intended order's saved Cancelled status, and run the ordinary upgrade check/migration.

Target MySQL concurrency and migration, actual Docker/Apache/proxy operation, public remote access and real phone/tablet behavior were not tested in this workspace. Real Gmail delivery and physical owner hardware were not retested. The repair preserves their existing configuration and does not claim that these deployment checks passed.
