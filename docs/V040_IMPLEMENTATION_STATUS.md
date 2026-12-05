> Historical v0.4 record, retained for provenance.

# Implementation status — v0.4.0

This release revises the supplied EC-IPOMS v0.3.0 project in place. The matching SDD is `EC-IPOMS_SDD_v0.4.0_Small_Cafe.docx`, produced from the supplied SDD template. The source retains the original six modules and existing UI design. Attendance is excluded.

## Implemented and locally verified

| Area | Implemented behavior and evidence boundary |
| --- | --- |
| Profiles | Business Owner or Lead Operator, resolved from current database authority. Legacy role IDs and historical identities remain. Service checks reject a former non-owner administrator's owner actions. |
| Ordinary onboarding | Owner-approved email invitation, mailbox proof, self-chosen password/PIN, immediate employee activation. No mandatory TOTP or additional staff approval. Actual browser/kernel flow tested with synthetic email proofs. |
| Owner protection | Password preauthentication cannot use business routes. Eligible hardware authentication, fresh sensitive proofs, primary/spare enrollment and separately approved promotion remain. Test factors verify control flow; physical hardware remains untested. |
| Routine operations | Personal Lead PIN/password access across orders, payments, receipts, kitchen, sessions/refills, receiving/counts, reporting/opening/balanced closing. Owner-only corrections and variance approval remain. Service, browser and selected native MySQL checks cover these boundaries. |
| Counts | Append-only observation of expected/observed stock and variance, with employee/time and retry key. Does not change stock. Ledger adjustment requires protected approval. |
| Gmail/worker | PHPMailer Gmail-compatible encrypted configuration, encrypted transactional outbox, automatic scheduler scripts, key/epoch check, queue status, leases and bounded retries. File transport and real vendor construction tested; no live Gmail delivery. |
| Upgrade | Original schema and migrations 001/002 preserved. Additive 003 adds inventory counts and invalidates old sessions/pending approvals once. Read-only preflight guards the installed data/configuration pair before migration. See upgrade tests and guide. |
| Dependencies | Actual Composer install, genuine lockfile, platform checks, strict validation, compatibility smoke test and clean dependency audit in the stated environment. |
| Native database | Disposable MySQL 8.0.46, v0.3 migration/data preservation, actual least-privilege users, selected concurrent payment/invoice/receiving/refill checks. Exact deployment MySQL 8.4 remains to be verified. |
| UI | Actual Chrome driving the actual local PHP kernel; desktop and phone views visually inspected. Synthetic SQLite fixtures and test owner proof only. |

The exact executed counts, dates and result paths are recorded in `qa/v0.4.0-verification.json`. Historical v0.2/v0.3 QA is retained for traceability and is not counted again.

## Deployment checks still required

- Run the locked dependency/platform checks on the actual PHP and MySQL **8.4** host; review Apache/HTTPS, OS/DB privileges, PHP trust store, capacity, source integrity and recovery custody.
- Complete real owner primary/spare hardware ceremonies on the final origin/RP ID, including retry, revocation and recovery. The adapter's reviewed AAGUID allow-list, backup flags and physical witnessing are not an integrated FIDO Metadata Service/manufacturer-certificate trust assessment.
- Configure a real eligible Gmail/Workspace account and App Password; verify SMTP acceptance **and inbox arrival**, invalid/expired codes, bounces/quotas, network outage and retry. No credential or actual delivery is included.
- Install one automatic mail schedule, test its restricted identity and private ACLs, monitor queue status, and verify startup after reboot. Windows Task Scheduler and Linux service installation were not executed here.
- Rehearse an authenticated backup through a clean MySQL import, preserved/rotated epoch handling, later revocation reconciliation, owner verification and reopening. Synthetic encrypted backup round trips are not a full disaster-recovery drill.
- Verify independent audit storage, retention and real S3/IAM/Object Lock if selected. Directory export does not protect against a host administrator.
- Confirm actual business identifiers, menu/rates, merchant evidence, applicable invoice/discount rules and printer behavior. Demo invoices are explicitly labelled. No statutory accreditation is asserted.

## Deliberate scope

There is no attendance, payroll, online ordering, delivery integration, mobile-native app, automatic payment-gateway settlement, split tender, installments or partial-refund workflow. Noncash payments/refunds record and reconcile externally verified merchant evidence. Browser printing has no bundled printer/cash-drawer driver. The kitchen queue covers the agreed Unli initial/refill process.

No account hard delete, administrator password setter, impersonation route, arbitrary browser SQL or developer-owned owner login is introduced. The normal factory always uses the real cryptographic library provider; test doubles are isolated to tests. The source supplies no importer for unrelated prototype/legacy schemas. A failed preflight must be investigated against a restored copy; it is not permission to reset data.

A locally tested implementation becomes deployment verified only after the relevant target-environment evidence has been collected. No protection can survive simultaneous control of executable code, database root, operating system and every independent recovery store.
