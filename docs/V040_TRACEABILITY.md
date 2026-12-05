> Historical v0.4 record, retained for provenance.

# Source and SDD traceability — v0.4.0

The revision basis is the supplied **EC-IPOMS_POS_Simplified_v0.3.0(1).zip** and **EC-IPOMS_SDD_v0.3.0_Simplified(1).docx**. The delivered source is the same project revised in place. The delivered **EC-IPOMS_SDD_v0.4.0_Small_Cafe.docx** retains that SDD's template, sections and full data dictionary, updated to match this release. Accessible earlier unfinished v0.4.0 work was sought; no recoverable source artifact was found, so no inaccessible work is represented as reused.

| Requirement | Existing implementation ownership | Current evidence |
| --- | --- | --- |
| Two profiles and personal identity | Gate, Identity, TerminalAccess, Governance; original staff/role records retained | Small-café, terminal and browser tests |
| Approved email employee onboarding | Identity, MailProofs, personal password/PIN UI | Small-café and actual HTTP/browser flows |
| Strong owner authentication/custody | Factors, LibraryFactors, BootstrapOwners, Recovery, Governance | Service control-flow tests and real vendor option smoke tests; physical device checks pending |
| Orders/payments/invoices | Pos, Billing, Finance, existing POS/order/receipt screens | Domain, corrective, browser and selected native MySQL checks |
| Kitchen/sessions/refills/flavor availability | Sessions, Catalog, Reports | Domain/terminal/small-café, browser rendering and MySQL race checks |
| Penalty assessment/collection | Penalties, Pos, Finance | Existing domain regressions; protected void/refund remains owner-only |
| Routine stock receiving/counts | Inventory plus additive inventory_counts table | Small-café, browser and native MySQL preservation/privilege checks |
| Reporting and closing | Reports, Finance; physical counted cash confirmation | Service/browser; variance requires protected exact-snapshot approval |
| Gmail and automatic worker | MailProofs, MailWorker, CLI and deployment scripts | File/outbox tests, real PHPMailer construction, native MySQL worker grants; live delivery/scheduler pending |
| Safe upgrade | Original 001/002; additive 003; Migrator preflight and upgrade guide | Upgrade and native MySQL preservation checks |
| Audit/backup/operations | Audit, Maintenance, deployment examples | Existing service integrity and synthetic authenticated backup round trips; full restore pending |
| Attendance excluded | No attendance module, UI, API, tables or jobs introduced | Release scope/source review |

The six business modules are unchanged. Email, security, audit and persistence support them within the existing modular PHP application. No replacement framework, attendance subsystem or separate message broker is introduced.

Physical names use plural snake_case and stable `id` identifiers. Money is signed integer centavos, and stock is signed integer ten-thousandths of its base unit. Four **legacy stored role rows** remain for historical/FK integrity; they are not four current user profiles. Runtime authority always resolves protected `is_owner` to Business Owner or Lead Operator. Owner changes remain governed separately from personal identity and PIN setup.

The full schema contains **53 application tables** plus migration history. The initial schema and migrations 001/002 remain unchanged. Migration 003 adds the inventory observation table and records its checksum; it does not rebuild historical invoices, change stock, reset user IDs or replace private keys. Existing authentication sessions are revoked and pending proposals cancelled once so obsolete authority cannot survive the revision. Completed approvals and historical audit/business records remain.

This upgrade supports the supplied project's own recorded schema. It does not claim a general importer for unrelated legacy databases. Preserve and map those records through a separately reviewed importer if such a database is encountered.

The current API index is `API_ROUTES.md`. Exact executed verification and remaining deployment checks are in `TESTING.md` and `qa/v0.4.0-verification.json`. Historical screenshots and earlier QA results are retained as labelled history; current UI schematics in the matching SDD describe the revised behavior.
