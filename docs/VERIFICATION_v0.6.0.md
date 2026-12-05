# EC-IPOMS v0.6.0 — verification and deployment boundary

Recorded **19 November 2026 (Asia/Manila)** for the supplied revised source. **594 automated checks passed; 0 failed.** This is a source verification total, not a certification that the café host, tax configuration or real external services have been deployed. Each suite is counted once. Earlier files named for v0.4, v0.5 or presentation releases remain historical provenance.

## Executed current checks

| Area | Result | What was actually exercised |
| --- | ---: | --- |
| Native domain/service suites | 498/498 | 22 PHP 8.4 suites with native PDO SQLite and locked libraries: catalog, inventory, named diners/refills, billing/discounts, approvals, reports, accounts, outbox/file sink, lifecycle decisions, upgrade preflight and actual Dompdf PDF generation. |
| Kernel dispatch integration | 10/10 | Actual route dispatch with synthetic password/PIN sessions: owner editing boundaries, receiving/photo endpoint, anonymous denial, blocked new refund, allowed operator actions and nonduplicated summary-sale reporting. No HTTP socket or transport/CSRF test. |
| Current frontend | 30/30 | Shipped JavaScript in jsdom with actual PHP service-generated response fixtures. Checks contextual filters, clear menu controls, supplier/photo fields, exact interrupted-receiving retry, summaries, role visibility and replacement of report output. Writes are intercepted request-contract checks. |
| Safe upgrade orchestration | 47/47 | Actual shell and PowerShell 7.7 on Linux with fake Docker, actual PHP snapshot/profile helper and mock mysqldump. Checks matching project/volume/private identity, writer shutdown, verified backup before migration, profile changes, failures and restart decisions. |
| Readiness entrypoint | 9/9 | Actual `public/health.php` in native CLI child processes with PDO SQLite: migration 008 required, epoch/key/config failures, POST rejection, stopped admission and recovery. Status/body and zero database mutations are checked. |
| **Total** | **594/594** | Native services and controlled test adapters only; limitations are stated per row. |

Evidence is in `docs/qa/v0.6.0/verification.json` and the adjacent five suite reports. The 498 aggregate already includes 23 catalog checks, 24 receiving checks and 85 billing/summary/PDF checks; they must not be added a second time.

The separate source gate passed PHP syntax for **117 files**, JavaScript syntax for both `app.js` and `control.js`, and the existing source-structure checks. These are not added to the 594 behavior total.

## UI, PDFs and documents

The actual current frontend produced 21 desktop/phone-width static views through WeasyPrint 70. They were visually reviewed, including POS filters/cards, menu editing, receiving and saved-photo history, settings, summary, reports, sign-in and optional device setup. Width media rules and closed/collapsed controls were explicitly adapted to paged rendering. Chromium could not launch because this runtime blocks the required sockets; native browser/phone interaction is not claimed.

Actual Dompdf 3.1.6 generated the payment summaries, including an SC/PWD example. The summaries retain itemized amounts and show one compact “Customer payment summary · Not a tax invoice” footer without invented VAT/TIN fields. Public copies omit private beneficiary/buyer information. Static UI images are not substituted for this actual PDF-renderer evidence.

The revised SDD and RTM retain their supplied templates and tables. They distinguish implementation, native test evidence, assumptions and pending deployment/teacher acceptance. Their rendered pages were reviewed separately. No teacher signature, business confirmation or live-service result was invented.

## Data-preservation checks

The baseline is `EC-IPOMS_v0.5.2_Presentation_Revision.zip`, SHA-256 `739d17bdee83e4666771c2c83dda8a7e09449909d2313e19a43e2351c3ddff7b`. Migration 008 adds four tables. A byte comparison confirmed 17 files unchanged: the earlier migrations/schema, supplied menu JSON, lockfile and corrected LAN Dockerfile. See `docs/qa/v0.6.0/preservation-results.json`. New catalog setup is repeat-safe and retains edited/custom rows, stock and historic transactions. Optional classroom assumptions do not add physical stock.

The updater received an independent source review and the 47-case orchestration suite. It preserves the existing project/database/proxy/Tailscale namespace and private configuration, builds before downtime, stops writers, verifies a private configuration/SQL snapshot, then migrates/prepares/verifies the audit chain. A failed update leaves explicit recovery guidance and attempts to keep writers stopped. This is not proof of a successful native MySQL restore; the guide requires a separate restore rehearsal.

## Still to verify on the actual installation

- Rebuild the Docker images and run the updater against the existing MySQL 8.4 volume; verify migration 008, startup health and preserved records.
- Rehearse backup restoration on a separate disposable MySQL instance, without overwriting the running database.
- Run the Windows helper on Windows PowerShell 5.1/NTFS if that is the deployment target. Current PowerShell execution was on Linux.
- Open the saved HTTPS address on the real phone/tablet and on the remote classmate's network. Test browser trust, login, touch/scroll, QR sharing and PDF preview/download.
- Confirm the preserved Gmail sender and automatic worker deliver an invitation, verification and password reset to a real inbox. Current tests use the file sink only.
- Enroll real owner security factors before business handover. Synthetic test factors and the teaching owner do not prove hardware authentication.
- Confirm actual seller registration/invoicing, eligible ID evidence and measured portions/assumed menu variants with the business. A payment summary is not a registered tax invoice or an ID-authentication certificate.

See [TESTING.md](TESTING.md) for reproducible source runners and [UPDATING_v0.6.0.md](../UPDATING_v0.6.0.md) for the existing-install procedure.
