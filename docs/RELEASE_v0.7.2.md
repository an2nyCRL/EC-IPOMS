# EC-IPOMS v0.7.2 — portion selection and workflow review

Prepared on **25 November 2026, Asia/Manila**. This complete release includes all v0.7.1 account, role, table, inventory, reporting and supplied-payment-QR changes, plus the control and workflow corrections below. Use [UPDATING_v0.7.2.md](../UPDATING_v0.7.2.md) for an existing installation. The existing folder, accounts, database and Docker project remain in use.

## Unli flavors: tap a portion

The current business rule is **two different flavors per diner, three pieces per flavor** for the first serving: six pieces total. Selecting a flavor now adds a full three-piece portion immediately. Selecting it again removes that portion. There is no one-piece increment/decrement loop.

For one diner, two flavor selections complete the first serving. For a group, staff can select two flavors and choose **Use these 2 flavors for everyone**. If preferences differ, enter the number of diners who want each flavor; the display converts that count into pieces automatically. For example, four diners taking the same pair need 12 pieces of each flavor, 24 pieces total. These are group preparation totals, not a named diner-to-flavor assignment record.

The picker shows selected portions, remaining portions and the total. Unselected flavors become unavailable once the allocation is complete, while selected choices remain removable. Larger flavor lists include search, a clear action and a useful no-results state. Incomplete or invalid first servings cannot be saved. New cart orders, saved unpaid orders, initial kitchen allocations and wing refills use the same picker.

Refills can be smaller than a first serving: request one three-piece portion, or up to two different three-piece portions per selected eligible diner. The server checks multiples of three, each flavor's diner limit and the round total. Each diner's paid entitlement and existing timer still control eligibility.

Historical paid/prepared batches and accepted retry results keep their original quantities. An older unpaid order with incompatible first flavors is sent to explicit review before payment. The system does not silently round a stored 4+2 allocation or turn one six-piece flavor into two different flavors. Choosing or preparing flavors does not start the two-hour timer; actual serving does.

## Controls now follow the state of the work

| Area | Changes and resulting behavior |
| --- | --- |
| Shared forms and dialogs | Consistent inline errors, focus on the field needing attention, collapsed sections opened before focus, preserved disabled controls, duplicate-submit guards and focus returned after closing a dialog. |
| Account creation and recovery | Expired links offer a purpose-appropriate next step. Nonsecret registration details survive recovery; password fields are cleared. Old success messages clear when a form is edited or resubmitted. |
| My Account | A conflicting edit can load current server values while retaining the person's changed fields. Competing changes are explained and require deliberate review. Security sections open before focusing an error. |
| Staff access | Search/filter empty states explain what was searched. Clear is disabled when there is nothing to clear. Approval retains a useful focus position when a card leaves the pending list. |
| POS and order editing | Cancelling Clear order preserves the kitchen note and flavor choices. Removing the last Unli line clears obsolete first-flavor data. Selecting an additional item starts its quantity at one. Student evidence is shown only for applicable items. |
| Payments | Cash and noncash fields have matching labels and behavior. Switching methods preserves a cash-entry draft. Noncash totals say amount to verify; actual receipt confirmation is still required. Changing Senior/PWD eligibility clears the previous document's assertions. |
| Approvals | Action names use readable wording. Cashiers can inspect and execute their own independently approved discount-review request; unrelated users remain excluded. Cancelling password confirmation stops the protected evidence lookup. |
| Customer receipt links | Creating a replacement QR explains that previous shared links stop working and waits for confirmation. Retrying a failed QR display does not create another replacement link. Intentionally blank receipt footer text remains blank. |
| Tables and dining | Natural table ordering, search and availability filters, retained filters on refresh, useful empty states and clearer open-order/served actions. Occupied regular visits cannot be edited as if the table were available. |
| Kitchen and Unli service | Held work does not show preparation or serving actions that the server would reject. Eligible diner selection includes a clear select-all control and selected count. Queue refresh retains keyboard focus. An interrupted update visibly identifies the screen as showing its last loaded records. An older poll cannot overwrite a newer completed action. |
| Inventory | Archived choices remain visible instead of silently selecting a replacement. Receiving drafts are kept per item and unit. Zero-stock actions lead to receiving. Count conflicts offer a fresh count and retain review details. Batches needing dates are included in expiry review under the current item policy. |
| Purchasing | Decision dialogs show actual items, quantities and costs. Cancellation wording follows purchase state. Delivery references and recorders are visible. An uncertain edited purchase first checks the saved record rather than blindly repeating the write. |
| Reports and closing | Readable enum labels, clear date presets and staff-filter meaning, accurate retry paging and unchanged full CSV data. Refreshing closing figures preserves the physical cash count and explanation while requiring fresh confirmation. A freshly closed day cannot retain cached open-day controls. The Tables & dining shortcut opens the intended workspace. |

The [UI/UX review](UI_UX_REVIEW_v0.7.2.md) records the wider screen/control map and the distinction between inspected controls and executed test scenarios. The [verification record](VERIFICATION_v0.7.2.md) lists final counts, evidence files and limitations.

## Earlier requested features remain included

The [v0.7.1 feature guide](RELEASE_v0.7.1.md) documents the complete account and operational foundation. In this release:

- Employees register themselves, verify a five-minute email link and wait for the owner's role approval. Owner setup is restricted to the mailbox selected locally for an unclaimed installation.
- The six workspaces remain Business Owner, Lead Operator, Cashier, Kitchen Staff, Inventory Staff and Inventory Viewer. Financial and write permissions are enforced on the server.
- Account completion and recovery use emailed links. Password visibility controls, personal phone and emergency-contact details remain available. Password creation remains 15–64 characters for password-only sign-in, as documented in the existing security decision; this release does not change saved password hashes.
- Regular and Unli orders share table visits. Adding another order does not restart a running diner timer.
- Menu descriptions and suggested drink sizes remain editable. They are presentation suggestions, not measured recipe or supplier data.
- Inventory retains expiry batches, suppliers, purchase requests, approval, ordering, partial receiving, usage, waste and reviewed counts. Staff explicitly record stock movements; ordinary sales do not deduct guessed recipes.
- Operational reports keep actor attribution and distinguish historical movement ranges from current stock snapshots.
- The supplied GCash receiving QR remains byte-for-byte unchanged. Owner-uploaded overrides and a saved removal continue to take precedence. The displayed image is not a live payment-provider confirmation.

## Update and validation scope

There is **no new migration after 012**. Installations already on v0.7.0 or v0.7.1 retain the same schema; completed v0.6.3 installations receive the existing additive migrations through 012. The updater checks unfinished café work, verifies a database/configuration backup and retains the existing database and Tailscale identities. Do not fresh-install or reseed an existing café installation.

This release was checked through source review, executable DOM interactions, native PHP services, CSV exports and the shell updater with a mocked Docker adapter. It has not been rendered or visually verified on the target Mac/tablets. Actual Docker startup, MySQL concurrency, SMTP delivery, external Funnel reachability, print layout, camera scanning and real payment acceptance require the installed environment. Those limits are recorded rather than described as passing.
