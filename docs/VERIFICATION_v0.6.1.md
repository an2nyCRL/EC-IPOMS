# EC-IPOMS v0.6.1 verification and deployment boundary

Recorded 19 November 2026 (Asia/Manila). This focused correction records the project user's report that the business owner confirmed Eclissi Cafe is non-VAT. New customer summaries use non-VAT selling-price calculations. The report is not presented as independent government verification or official POS/invoice registration.

**250 scoped automated checks passed; 0 failed.** Each suite is counted once. The prior v0.6.0 report retains its historical 594 checks and is not added to this total.

## Current executed checks

| Area | Passed | Scope |
| --- | ---: | --- |
| New non-VAT confirmation | 16 | Fresh defaults, exact guarded conversion, changed/registered profile preservation, old/new tax buckets, eligible discounts, paid snapshots and actual PDF output. |
| Customer summaries/refunds | 17 | Saved summaries, privacy, unpaid refresh, deferred new refunds and retained historical resolution. |
| Main integration regression | 45 | Native financial/operations services with synthetic owner factors and file-mail sink. |
| Billing/invoice regression | 28 | Integer VAT/non-VAT amounts, saved profiles, numbering and financial report behavior. |
| Defense billing regression | 20 | Retained tax/evidence and protected profile boundaries. |
| Presentation PDF regression | 20 | Actual locked Dompdf generation and retained historical output. |
| Kernel route dispatch | 10 | Real dispatcher/services/synthetic sessions; no HTTP socket or transport/CSRF test. |
| Frontend JavaScript | 32 | Shipped app.js in jsdom with actual PHP response fixtures; write requests intercepted. Includes both confirmed and preserved-unconfirmed settings branches. |
| Upgrade orchestration | 47 | Actual shell and PowerShell 7 on Linux with mocked Docker/mysqldump and actual PHP private-file helpers. |
| Real CLI upgrade/setup order | 9 | Seven actual PHP/PDO SQLite CLI scenarios plus two automated fresh-script command-order checks. |
| Preparation result handling | 6 | Applied/replayed/review-needed results through both actual upgrade runners, using mocked Docker. |
| **Total** | **250** | Scoped automated checks; no target-host deployment claim. |

Evidence is in `docs/qa/v0.6.1/verification.json` and the adjacent individual reports. The 146 billing/integration subtotal already includes the 16+17+45+28+20+20 rows above; do not add it again.

## Syntax and retained data definitions

The separate source gate passed native PHP 8.4.27 syntax for **119 files**, JavaScript syntax for **app.js and control.js**, and the retained syntax/structure gate **8/8**. Before/after source hashes confirm no concurrent edits during that gate. These are not added to the 250 checks.

A direct comparison with the delivered v0.6.0 Complete ZIP confirms **19 protected files are byte-identical**: all 16 migration/schema PHP/SQL files, the supplied café menu JSON, composer.lock and Dockerfile.lan. There is no new database migration beyond 008. The CLI fixtures check prior financial/identity records, original invoice snapshots, sequence counters and private configuration bytes, including no-write replay.

## UI and PDF review

The current source produced 22 static desktop/phone-width DOM/CSS views. The changed expanded non-VAT purpose note, phone payment summary and desktop sales report were visually re-inspected and passed. Other unchanged layouts retain the earlier v0.6.0 visual evidence. Static rendering uses WeasyPrint with explicit media-width, closed-control and dialog substitutions. It is not a native browser/touch/phone acceptance test.

Actual locked Dompdf 3.1.6 generated the current non-VAT PWD summary. Its one-page output was visually inspected: eligible PHP449.00, discount PHP89.80 and total paid PHP359.20, with no VAT line or private beneficiary identity and one compact “Customer payment summary · Not a tax invoice” footer. The transaction date and item in this PDF are synthetic test data, not café activity.

The matching SDD and RTM keep their existing templates, distinguish the owner-reported business fact from registration acceptance, and retain dated historical evidence. Their final rendered pages were reviewed separately.

## Upgrade behavior

`prepare-cafe` records the confirmation once for the exact known v0.6.0 unconfirmed Eclissi profile. It also recognizes the exact unchanged fictional defense-0.5.1 Eclissi profile for the cumulative update. An altered identity, real/custom tax setting or registered profile is preserved and returns `review_needed`. Read that result before concluding a preserved profile was converted.

Future sales record `NON-VAT`; old unconfirmed summaries remain unconfirmed and historical VAT snapshots remain VAT. Reports classify each payment once using its own saved profile. Payment totals, issued records, keys, database volumes, saved addresses and Gmail configuration are not reset.

## Still to verify on the actual host

- Build/start the Docker images and run the updater against the existing MySQL volume; inspect the preparation result and preserved records.
- Rehearse database restoration on a separate disposable MySQL instance. Do not overwrite the working database as a test.
- Check Windows PowerShell 5.1/NTFS behavior on Windows if applicable; current PowerShell execution was on Linux.
- Test the real phone/tablet browser, certificate trust, touch interaction, customer QR and PDF download on the selected LAN/remote address.
- Confirm the preserved Gmail sender/automatic worker deliver an invitation, verification message and password reset to an actual inbox. No live SMTP or inbox test was performed here.
- Enroll genuine owner authentication factors and confirm official invoice registration/identifiers and discount ID acceptance before business handover. The reported non-VAT status does not itself register a POS or verify an ID.

See `UPDATING_v0.6.1.md` and `docs/TESTING.md` for the installation procedure and reproducible scoped checks.
