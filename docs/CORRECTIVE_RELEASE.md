> Historical v0.2.0 release notes. Current behavior, profiles, onboarding, Gmail setup and verification are documented by README.md, TESTING.md and UPGRADE_0.4.0.md. Earlier restrictions or pending-check statements below describe that historical build.

# Corrective release 0.2.0

## Status and basis

This release applies the R01-R18 findings from `EC-IPOMS_POS_Independent_Review.md` to the original v0.1.0 source. It retains the six business modules, plain PHP/PDO design, existing financial/state controls and security-revised SDD baseline. It is an implementation candidate, not a production certification or a claim of zero undiscovered defects.

The original source ZIP SHA-256 was `705e2c5f3432d5c3c4cc0e05eb255304ea0024e00def2bd5a1257dc23ce082e5`.

## Applied repairs and regression evidence

| Finding | Change applied | Verification included |
|---|---|---|
| R01 - unfinished work hidden by newer history | Server filters actionable sessions, initial batches, refills, penalties, adjustments and approvals before applying bounded pagination. Active queues are oldest-first; history is separately browsable. | `tests/corrective.php`: an old pending refill survives 200 newer completed rows, an occupied session survives 120 released rows, 105 actionable requests are reachable across three pages, unpaid penalties and unresolved adjustments remain visible. HTTP checks verify response contracts. |
| R02 - expired/revoked sensitive screens | One access-failure handler closes/clears sensitive dialogs, cancels old reads and clears account-scoped client state. All normal pages check idle/absolute deadlines and poll access. Human activity is separate from passive polling. A network-failed logout still locks the screen and warns that server logout was not confirmed. | Client tests inject 401 and 403 access revocation, quiet idle expiry, revocation during an open checkout, passive polls and failed network logout. Actual HTTP checks verify passive polls do not refresh idle. |
| R03 - fresh-factor expiry | A separate reauthentication dialog preserves the in-memory form. It never automatically replays a business write; the operator reconfirms and the server revalidates. | Client tests preserve amount/operation and verify one payment request before explicit reconfirmation; cancel keeps the form. Actual HTTP 428 -> fresh factor -> explicit identical retry preserves the original settlement. |
| R04 - delayed navigation | Navigation generations, abortable reads and login generations reject obsolete success/error responses. | Delayed order response and delayed error are released after a newer POS view; neither replaces it. |
| R05 - lost cart edits | Cart mutation/navigation is blocked during its commit. An uncertain save retains the exact draft/key and checks the saved result before retry. | Delayed-save test attempts new cart edits; uncertain-save test confirms only one order-create call. |
| R06 - unreachable Sign out | Sidebar navigation scrolls independently; identity and Sign out remain outside the scroll area. | 1366x600 bounds check and screenshot; additional short/narrow view sweep. |
| R07 - mobile drawer | Labelled close control, backdrop, Escape handling, expanded state and focus restoration. | Phone close/Escape/backdrop regression. |
| R08 - phone cart below menu | Fixed phone cart summary and an accessible cart drawer replace the need to scroll past the catalogue. Desktop/tablet side-by-side view retained. | 36-menu-item phone test checks that cart summary and Save remain reachable, keyboard dismissal/focus and target dimensions. |
| R09 - payment feedback and uncertainty | Live advisory change/shortfall preview; noncash selection shows required merchant evidence. Uncertain payment retains payload/key and resolves saved state first. | Amount due 224.00 / tender 300.00 -> change 76.00; tender 200.00 -> shortfall 24.00. Noncash requirements and one-create uncertain-payment recovery tested. Server remains authoritative. |
| R10 - inaccessible history pages | Order paging/date/status/search, separate queue histories, day lists, inventory movement history, login-session history and audit paging. Current business day is independent of selected history page. | SQL page/date tests, HTTP envelope checks, browser Next/date-filter checks and rendered paging controls. |
| R11 - misleading permissions | UI uses actor/state eligibility and server-provided approval eligibility. Lead Operators are not shown forbidden cashier financial actions. Quorum/signers/versions still rechecked server-side. | Actual module permission metadata tests, Lead Operator control absence and approval eligibility browser tests; original HTTP forbidden-role checks retained. |
| R12 - incomplete operator entry paths | Added pre-invoice correction proposals, penalty-payment refund proposals, new menu lines in pending-order edits, category editing and manual receipt-code entry. | Client tests both open forms and inspect outgoing action/target/version/value payloads for edits, corrections, penalties and categories. Backend tests and original finance tests remain. |
| R13 - consumed proof retried incorrectly | Factor-change and enrollment-resume flows retain their already-verified purpose-bound grant during the in-memory flow. Ambiguous continuation queries enrollment state. No used email code is made reusable. | Injected transient continuation failure twice: one email-code verification, repeated continuation with the existing proof. |
| R14 - incomplete credential throttle | Persistent first-attempt-anchored counters plus fifteen-minute cooldown across wall-clock boundaries. Shared current-password budget across change-password/email/factor paths. Counters survive business rollback; account is not disabled. | SQL-backed wrong-password, cross-route, window-boundary and post-cooldown tests. |
| R15 - informational contrast | Darker muted/gold/pending text tokens preserve the green/cream visual direction. | Corrected tested foreground/background pairs exceed 4.5:1; no claim of a complete accessibility certification. |
| R16 - dialog names and touch targets | Dialog headings are programmatically associated. Quantity controls use at least 44x44 CSS pixels and item-specific names. Mobile cart keyboard control added. | Chromium accessibility-name, target-size and focus tests. |
| R17 - inventory status/threshold | Inactive lifecycle status is separate from active stock warnings. Unchanged existing zero threshold survives metadata edits; changing a positive threshold to zero is still rejected. | Client label test, SQL metadata/threshold regression and category version test. |
| R18 - maintainability and operator terminology | Expanded authored PHP/JS/CSS into readable blocks, centralized request/session/dialog/paging helpers, added source checks and regression runners. Named ingredient selectors, normal percentage entry and readable approval payloads replace raw operator-facing units/JSON. | Eight syntax/structure gates; browser handler checks across the layout sweep; 20% becomes 2000 server basis points in a posted approval. No framework added. Full static type analysis is not claimed. |

## API and upgrade compatibility

The database schema is unchanged from the original v0.1.0 source. Do not reset data as part of this upgrade. Lists now return explicit `{items, page, page_size, total, has_more}` envelopes; **replace the frontend and backend together**, then hard-refresh open browser tabs. The shell uses versioned asset URLs. Keep private configuration and storage backed up and outside `public/`.

New read/reconciliation boundaries include `GET /penalty`, `POST /orders/status`, `POST /payments/status` and `POST /auth/activity`. See `API_ROUTES.md`. A submission lookup never records a new payment. An unavailable lookup is not proof that payment failed.

The same-source v0.1.0 upgrade is not a migration from an unrelated earlier production/SRS database. A legacy importer remains a separate release gate.

## Actual verification versus remaining gates

The results under `docs/qa/` include 45 domain checks, 14 additional security/tools checks, 21 corrective module checks, 45 HTTP checks, 28 original view renders, 12 original dialog renders, 42 corrective client scenarios and 8 source-structure/syntax checks. Forty-nine PHP files parse. The four layout-sweep scenarios contain 44 rendered views; do not count those again as separate end-to-end tests.

SQL execution used an isolated SQLite FFI adapter; factors used an explicit test provider. HTTP routes were exercised with Python requests. Browser tests used actual JavaScript/CSS with captured/synthetic responses and deliberate failure injection. A direct Chromium-to-local-HTTP attempt was blocked at navigation by the environment policy; no workflow ran through that path and no bypass was attempted. Its blocked evidence is preserved and is not counted as passing.

Still required before live use: genuine Composer resolution/lockfile and vendor smoke/audit; MySQL/InnoDB migrations, permissions and concurrent multi-connection tests; actual authenticator/hardware-key ceremonies; real SMTP and mailbox delivery; deployment TLS/network/printing/load checks; verified fiscal/merchant configuration; independent archive permissions and full restore/revocation rehearsal. See `IMPLEMENTATION_STATUS.md`, `TESTING.md` and `OPERATIONS.md`.

No live cafe accounts, merchant transfers, emails or production records were changed. Synthetic menu prices, identity names and example.test addresses in QA images are test fixtures, not cafe data.
