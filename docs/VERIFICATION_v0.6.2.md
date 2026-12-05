# EC-IPOMS v0.6.2 verification and deployment boundary

Recorded 19 November 2026. This release revises the existing EC-IPOMS source and retains its database migration history. It adds explicit leftover checkout after timed service ends, removes duplicate dismiss actions from read-only dialogs, separates actual inventory records from menu availability, and retires tablet POS Controls.

**37 distinct suites report passing results.** Counts are presented per suite because service tests, parser assertions, mocked orchestration, HTTP checks and DOM checks establish different things. There is no combined grand total. Inventory receiving belongs to both the parent regression and inventory coverage groups and is counted once. Syntax checks and static visual review are separate evidence.

The current machine-readable record is `docs/qa/v0.6.2/current-verification-index.json`. Its evidence paths are relative to the project root. `docs/qa/v0.6.2/verification.json` is the release summary. Older result files remain for provenance and are not evidence that the current version passed native browser, MySQL, Docker or retired-controls tests.

## Current executed suites

| Suite | Passing checks | Executed scope |
| --- | ---: | --- |
| Main domain regression | 45/45 | PHP services / PDO SQLite; local file-mail sink |
| Security, tools and encrypted backup | 14/14 | native PHP child processes; PHP services / PDO SQLite |
| Corrective regressions | 21/21 | PHP services / PDO SQLite |
| Individual terminal and PIN access | 31/31 | PHP services / PDO SQLite |
| Two-profile small-cafe and onboarding | 21/21 | PHP services / PDO SQLite |
| Read-only migration preflight | 10/10 | native PHP child processes; PHP services / PDO SQLite |
| Encrypted mail worker and file transport | 17/17 | PHP services / PDO SQLite; local file-mail sink |
| Billing, preserved invoices and PDF rendering | 28/28 | PHP services / PDO SQLite; real PDF library |
| LAN configuration and proxy trust guards | 14/14 | PHP services / PDO SQLite; actual private-file helper |
| Configured billing and identity review | 20/20 | PHP services / PDO SQLite; real PDF library |
| Synthetic owner and individual PIN workflow | 9/9 | PHP services / PDO SQLite |
| Receiving, suppliers and private receipt photos | 24/24 | PHP services / PDO SQLite |
| Owner-reported non-VAT confirmation | 16/16 | PHP services / PDO SQLite; real PDF library |
| Downloadable customer summaries | 17/17 | PHP services / PDO SQLite; real PDF library |
| Locked dependency API compatibility | 6/6 | installed dependency APIs |
| Authenticated route dispatch | 13/13 | direct Kernel dispatch; no HTTP; PHP services / PDO SQLite |
| Closing operational blockers | 7/7 | PHP services / PDO SQLite |
| Readiness response and migration 009 gate | 9/9 | native PHP child processes |
| Data-preserving upgrade orchestration | 49/49 | real shell / mocked Docker; PowerShell7 on Linux / mocked Docker; actual private-file helper |
| Actual CLI 007/008 upgrade and summary retention | 9/9 | native PHP child processes; PHP services / PDO SQLite; source assertions |
| v0.6.2 leftover checkout after timer expiry | 19/19 | PHP services / PDO SQLite |
| v0.6.2 POS Controls retirement | 8/8 | native PHP child processes; PHP services / PDO SQLite; source assertions |
| v0.6.2 retired control HTTP boundary | 7/7 | real PHP HTTP loopback; PHP services / PDO SQLite |
| start-lan-results | 24/24 | real shell / mocked Docker |
| Remote configuration, provider status and data preservation | 58/58 | PHP services / PDO SQLite; actual private-file helper |
| Fresh Compose model validation | 24/24 | actual Compose parser |
| Remote Compose models | 28/28 | actual Compose parser |
| Fresh shell orchestration and guards | 38/38 | real shell / mocked Docker |
| Fresh PowerShell orchestration and guards | 37/37 | PowerShell7 on Linux / mocked Docker |
| Remote launcher orchestration | 47/47 | real shell / mocked Docker; PowerShell7 on Linux / mocked Docker |
| Remote Caddy routing and headers | 20/20 | actual Caddy / local HTTP fixtures |
| Manual stock use, waste and definitions | 24/24 | PHP services / PDO SQLite |
| Cafe catalog, cohorts and serving labels | 32/32 | PHP services / PDO SQLite |
| Named diner timers and independent inventory | 31/31 | PHP services / PDO SQLite |
| Classroom display settings and preserved inventory | 19/19 | PHP services / PDO SQLite |
| Simple menu editing and manual availability | 23/23 | PHP services / PDO SQLite |
| Changed frontend and dialog behavior | 51/51 | jsdom / intercepted writes |

All database-backed service fixtures used native PHP 8.4.27 with PDO SQLite and synthetic records. Owner authentication factors were test providers where specified. The separate dependency smoke suite exercises installed library APIs without authenticating to external services. The mail worker exercised encrypted queue handling and a private local file sink; Gmail configuration checks did not establish an SMTP connection or deliver mail.

The 310-check penalty/control group and the 153-check inventory group are group summaries of suites listed above. They are not additional suites. The frontend's 51 assertions are jsdom execution with service-generated fixtures and intercepted write requests. They are not 51 browser end-to-end transactions.

## What the changed behavior demonstrates

### Timed groups and leftover checkout

The focused 19-check suite covers the exact 7,200-second boundary, actual maintenance expiry, separate groups at one table, observed leftover assessments, collection, release guards, stale forms, replay and permission checks. Ending a timer stops new refills; it does not itself release the group or create a charge. A served, paid, unreleased group can still be selected for leftover recording. Recorded amounts are collected separately before release. Closing is blocked by unfinished operational work.

A reproduction against untouched v0.6.1 did not reproduce the reported disappearance: the old picker retained the expired named group and the old service accepted an assessment. The revised workflow makes eligibility explicit and provides a group-level entry point; this evidence does not establish the cause on the user's previous installation.

### Independent inventory and menu availability

The new manual inventory tests verify additive migration 009, proposed zero-stock purchased-item definitions, preservation of existing balances and history, explicit use/waste, optimistic versions, insufficient-stock rejection and repeat submissions. Sales, initial servings and refills no longer deduct inferred ingredient recipes or require recipe coverage. Operators record actual receiving, use, waste and counts, and set menu availability separately. Inventory receiving continues to retain suppliers and privately accessible receipt photos.

The proposed ingredient and packaging definitions are starting points inferred from the supplied menu. They are not a verified purchase list, measured recipes, opening stock, supplier records or deliveries. Old example balances and units are retained for review rather than silently converted into raw ingredients.

### Host startup and safe upgrading

The revised setup and launchers start the normal app, database, mail worker and proxy, with the optional preserved remote tunnel. Historical control routes and executable paths are inert. The updater stops only label-verified control services belonging to the saved project, disables their restart policies and preserves all volumes and private configuration.

The 49-check updater suite executes the real shell and Linux PowerShell scripts with a Docker test adapter, actual PHP private-file helpers, binary-copy fixtures and failure injection. Its mysqldump operation is mocked. The separate nine-check integration suite runs actual PHP upgrade-check, migrate, prepare-cafe and audit-check subprocesses against synthetic SQLite upgrade fixtures. Neither is a live Docker/MySQL upgrade rehearsal.

## Source and compatibility gates

Native PHP syntax passed for **126 PHP files**. JavaScript syntax passed for `public/assets/app.js` and the inert compatibility `public/assets/control.js`. These checks do not establish type correctness or browser behavior.

Direct byte comparisons with the delivered v0.6.1 Complete ZIP confirm **19 protected files are unchanged**: the 16 schema/migration PHP/SQL files through 008, the supplied cafe menu JSON, Composer lockfile and LAN Dockerfile. Migration009 is additive; its supplied MySQL SQL exactly matches the SQL generated from the PHP table definitions. That is a schema text-parity check, not live MySQL execution.

The final penalty suite was rerun after the unpaid-assessment/refund message correction and again passed 19/19. Evidence checksums are refreshed in the release index. The full source manifest separately identifies runtime files, including 009, the manual inventory setup, neutral operational-state helper, inventory source JSON and deployment/upgrader files. Test results are retained in the source ZIP but excluded from the runtime fingerprint.

## UI inspection

Fourteen final static views were visually inspected at 390, 768 and 1200 pixels. They include expired shared-table groups, the assessment form, the inventory screen and legacy stock review, use/waste, receiving-photo dismissal, refill history, serving labels and closing blockers. Read-only viewers have one Close action. Real forms retain distinct Cancel and record/save actions.

The actual frontend ran in jsdom against native PHP/PDO SQLite service response fixtures. Its DOM/CSS snapshots were rendered with WeasyPrint using explicit responsive-query, modal and collapsed-control substitutions. The installed Chromium attempt failed at socket creation with `Operation not permitted`. No native browser focus, scrolling, touch, physical phone/tablet, camera or native PDF-download behavior was verified in this revision. Static pages and DOM assertions are the evidence actually available.

## Prior results and corrected reruns

The first parent regression batch retained failures for small-cafe migration fixtures, upgrade preflight fixtures and an obsolete stock-failure payment expectation. The final individual logs and result files show 21/21, 10/10 and 28/28 respectively. The current index explicitly identifies those later results as superseding the failed batch entries; it does not erase or count the failed run as a success.

Historical native browser, MySQL, old HTTP and POS Controls results are excluded from current suite counts. The retired control test entrypoints return an explicit retired status rather than a fabricated passing count. Old migrations and records remain available for historical integrity.

## Delivery and checks remaining on the target host

Use the single `EC-IPOMS_v0.6.2_Complete.zip` as the complete source and full merge overlay. Follow `UPDATING_v0.6.2.md` in the existing installation, preserving `.env`, `storage`, private profiles, installed dependencies, the existing Docker project, data volume and access address. There is no separate partial Update ZIP. Matching documents are `EC-IPOMS_SDD_v0.6.2_Revised.docx` and `ENGGSF2_RTM_Checklist_EC-IPOMS_v0.6.2_Revised.docx`.

Remaining checks are:

- Run the real Docker build/start and data-preserving updater against the existing target MySQL installation. Check readiness, retained data and any preparation `review_needed` result.
- Verify MySQL grants, concurrent writers and locking; rehearse restoring the SQL/configuration backup on a separate disposable instance.
- Check native Windows PowerShell 5.1, NTFS and Docker Desktop where used. Executed PowerShell evidence here is version 7.7 on Linux.
- Test the actual phone/tablet browser, certificate trust, LAN or remote access, touch interaction, QR receipt link and PDF saving at the saved address.
- Test preserved Gmail SMTP credentials and actual invitation, verification and password-reset inbox delivery. No credentials were invented and no live delivery was tested here.
- Check genuine owner hardware authentication during business handover. The cafe's non-VAT status remains an owner-reported fact; identity verification, government registration, official invoice acceptance and measured stock definitions are not established by these tests.

The revised SDD and RTM are reviewed as separate document artifacts. Their rendering is not a system deployment test.
