# UI and UX review — v0.7.2

This review follows the controls through their workflow: choosing an action, entering or changing data, confirming a decision, handling an interrupted request, and finding the saved result. It covers the authentication, account, POS, dining, kitchen, inventory and reporting changes included in v0.7.2.

**Validation was limited to source review, JavaScript DOM/runtime checks, and disposable PHP service fixtures. No rendered-browser or physical-device validation was completed.** The coverage below identifies controls and states reviewed; it does not claim that every combination was executed or every pixel verified.

## 1. Unli wing choices

Wing flavors now use **3-piece portions**. The first serving requires **two distinct flavors per diner**, giving **6 pieces per diner**. Staff select a whole portion by tapping a flavor; tapping it again removes that portion. There is no one-piece stepper.

| Situation | Selection and limits |
| --- | --- |
| First serving for one diner | Two different flavors, 3 pieces each. A 4 + 2 split or 6 pieces of one flavor is rejected. |
| First serving for a group | Exactly 6 pieces per diner in total. Every flavor quantity is a multiple of 3, and one flavor cannot exceed 3 pieces times the number of diners. |
| Shared group preferences | Select two flavors and use **Use these 2 flavors for everyone**. The picker fills the quantities for the whole group. |
| Mixed group preferences | Enter how many diners want each selected flavor. The picker converts those counts into 3-piece portions and checks the group total. These are aggregate preparation quantities; the picker does not require a separate pair-entry form for every diner. |
| Wing refill | A smaller request is allowed: one 3-piece portion is valid. The maximum is 6 pieces per selected eligible diner, with no more than 3 pieces of any one flavor per selected diner. For one diner, a full 6-piece refill therefore requires two different flavors. |
| Side refill | Existing rice, drink and fries portion controls retain their own package and service rules; they do not accept wing-piece allocations. |

For example, three diners sharing the same two flavors produce **9 pieces of each flavor, 18 pieces total**. A mixed first serving can distribute those six 3-piece portions across more flavors, subject to the same per-flavor and total limits.

The picker exposes selected state, a running total and remaining portions. Larger flavor lists provide search and an empty-result reset. Selected values survive filtering. Unavailable previous choices require an explicit replacement; missing flavors cannot silently complete a first serving. The submit action is unavailable until the selection is valid.

The same portion rules are checked by the backend for new orders, first-serving edits and new wing refills. Refills still require eligible selected diners, a valid paid entitlement, an active service window, no service hold and no conflicting pending round. Another diner or another group cannot supply the selected group's entitlement.

### Existing orders and service history

An unpaid older order with incompatible first-serving choices must be reviewed **before payment**. Existing paid first servings and already accepted historical refills retain their saved quantities and can finish through their established workflow. The release does not rewrite historical portions to make them fit the new rule. Exact replay of an accepted historical refill remains protected against duplicate requests.

## 2. Authentication, accounts and staff access

| Controls and states reviewed | Resulting behavior |
| --- | --- |
| Sign-in fields, password reveal, submit, recovery and registration links | Uniform inline errors, accessible reveal state, pending-request locking and draft preservation remain available. Conditional entry options follow the server's configuration. |
| Employee and owner registration; verification request, resend and edit details | An expired link encountered during completion returns to the appropriate populated request form. Passwords are cleared. Another email is sent only after an explicit submission. |
| Password reset and email-change completion | Expired or invalid submissions stop retrying the dead token. Email-change recovery directs the signed-in user to My account rather than suggesting a password reset. Ordinary password validation preserves the current valid link and draft. |
| Profile/contact fields; Save details; Review latest details | A stale profile version requires review before another save. The review preserves edited fields, imports untouched remote changes and shows competing saved values. Individual saved values can be accepted without losing the rest of the draft. |
| Password, PIN and email disclosures; reveal and submit controls | A delayed error reopens its disclosure before focus moves to the field. Old success messages clear when the form changes. Blank PIN errors remain distinct from format and mismatch errors. |
| Employee search, status filters, Refresh and Clear search | Empty results identify the active scope. Search all accounts retains the query when another status contains matches. Not-approved accounts have a direct filter when relevant. |
| Approve, reject, change role, deactivate and reactivate | Role choice remains deliberate, owner identities remain protected, and reauthentication names the actual decision. Successful reauthentication does not automatically replay the business action. Approval can move focus to the next waiting account. |
| Staff contact disclosures and password-confirmation dialog | Empty contact disclosures are omitted; real disclosures retain their expanded state. Confirmation, cancellation, busy protection and return focus remain part of the shared dialog workflow. |

The employee-role enumeration remains **Lead Operator, Cashier, Kitchen Staff, Inventory Staff and Inventory Viewer**. Business Owner is a protected identity rather than an employee-role option. Account filters distinguish waiting for approval, active, inactive, not approved and all accounts.

## 3. POS, payments, dining and kitchen work

| Controls and states reviewed | Changes and preserved workflow |
| --- | --- |
| Cart item changes, first-serving choices, kitchen note, Clear order | Cancelling Clear order preserves flavor choices and the note. Removing the last Unli item clears its first-serving choices before a regular order is saved. Older unpaid invalid choices are routed to review before collection. |
| Order history filters and item editing | A reversed date range is identified inline without sending a search. Selecting an additional item starts its quantity at one; removing that selection disables the irrelevant quantity field. Student evidence is shown only when applicable. |
| Cash/GCash selection, amount and merchant confirmation | Switching to GCash uses the amount due and makes that amount read-only. Returning to cash restores the entered cash tender. Switching methods never asserts that the merchant has verified receipt of money. |
| Benefit/document selection and protected evidence | Changing the benefit resets document-specific details and verification assertions. A cashier can inspect and execute their own independently approved review within the existing authorization rules; another operator cannot use that approval or inspect the protected evidence through this path. |
| Receipt settings and replacement receipt links | An intentionally empty thank-you message stays empty. Pending settings saves freeze editing. Creating a replacement receipt link first explains that a previously shared link will stop working and requires confirmation. |
| Table search, all/occupied/available filters, Refresh and reset | Tables sort by table number and retain the current search/filter during refresh. Empty results offer a reset. Unpaid and ready orders are easier to find in each table's order list. |
| Start/Add order, open order, Confirm served, Unli service and Release table | An occupied table retains its current visit when another order is added. Release still checks orders, kitchen work and Unli groups. Table editing also recognizes occupied regular visits, not only Unli sessions. |
| Kitchen preparation, ready, handoff and cancellation | Service holds hide preparation and handoff actions while retaining permitted cancellation. Human-readable states distinguish waiting, preparing, ready to serve, served and cancelled. |
| Kitchen automatic updates and manual refresh | Button focus is restored after updates. Failed polling visibly identifies the last-loaded queue. An older in-flight poll cannot overwrite a newer completed action. |

No live GCash transfer, merchant verification, receipt-link delivery or production account action was performed by these automated checks.

## 4. Inventory and purchasing

### Stock definitions and everyday operations

The review covers the Stock, Batches & expiry, Purchasing, Suppliers and History sections; search, archive inclusion and pagination; and each generated item, receipt, usage, waste, count and batch form.

- **Archived selections:** Saved archived suppliers and items remain visible in editors. They must be deliberately replaced or cleared, avoiding silent substitution by the first active option. An item with stock cannot be selected for archive without first resolving its balance.
- **Counting units:** Pieces, units, bottles and portions require whole numbers. Grams and millilitres retain measured quantities. Unit hints and cost labels follow the selected item. A different counting unit requires a separate item after creation.
- **Receiving:** Each item has its own in-form quantity, cost and batch draft. Switching items does not carry a number into a different counting unit or erase the previous item's batch details. Photo errors reveal the supporting-details section and identify the upload field.
- **Use and waste:** Items without physical stock are excluded from use/waste selection and their stock rows offer receiving. Preparation is unavailable when usable stock is zero. The submit label identifies the selected action; batch-specific waste remains restricted to that batch.
- **Expiry:** Required dates, explicit no-expiry items and unreviewed tracking remain distinct. The Needs expiry review filter now includes undated batches made unusable by a required-date policy. It does not invent dates or change stock. Unknown opening-stock notices no longer appear under an Expired-only filter.
- **Counts:** An observation does not itself change the balance. A stale count offers a fresh count rather than an impossible correction. Independent review requirements are explained, and count details expose saved notes and review reasons after review.
- **Repeated actions:** Accessible names identify the relevant item, batch, count or purchase. Receipt-photo links announce that they open a new tab. Existing tab keyboard navigation, focus recovery and responsive table labels are retained.

### Purchase states and decisions

| Purchase state | Applicable action family |
| --- | --- |
| Draft | Details, edit, submit for approval and permitted cancellation. |
| Awaiting approval | Details, independent approval/rejection, and permitted cancellation. A lead's own request explains who must review it. |
| Approved | Record that the supplier order was placed, or request permitted cancellation. |
| Ordered | Receive a delivery or cancel the outstanding order where authorized. |
| Partly received | Receive another delivery or cancel the remainder; saved receipts remain in history. |
| Rejected | Edit and submit again through the draft workflow, or cancel where permitted. |
| Received / cancelled | Review the saved details and history. |

Decision dialogs show the actual supplier, items, quantities and costs. Marking an order placed or cancelled records the action in EC-IPOMS; supplier contact remains an operator step. Purchase details expose delivery references and recorder names already supplied by the endpoint.

Draft controls retain duplicate-item checks, quantity/cost validation, estimated totals and minimum/maximum line limits. With multiple suppliers and no saved/preferred choice, a supplier must be selected explicitly. Partial receiving keeps zero-quantity batch fields hidden and disabled; Fill outstanding activates the corresponding validation.

Interrupted keyed receipts/counts retain their original payload. An interrupted **purchase edit** checks the stored request before retrying: matching committed contents are acknowledged without repeating the edit; conflicting newer contents require reopening the current record. Frozen Add/Remove/Fill controls remain disabled through shared-dialog cleanup.

A saved write followed by a failed refresh remains identified as saved. Failed filtering or paging identifies the retained old records, and a later Next action does not skip the failed page.

## 5. Reports and business-day closing

Report controls retain the server-provided role-specific choices: sales, transactions, inventory, dining/kitchen and staff activity. Inventory-only roles retain their narrower report scope.

Quick ranges expose their selected state; custom dates clear that state. Staff options include role names, and pre-generation guidance explains the attribution for the chosen report. In particular, inventory movement/count filtering does not turn the current stock and expiry snapshots into one employee's stock balance.

Generation locks the relevant controls, keeps the previous report after failure, and marks changed filters until new results are generated. Business-day loading and retry remain independent of report generation. A failed business-day page retry reloads the requested destination rather than the previous page.

Known status, payment and entry enums use readable on-screen labels. CSV retains the original stored enum values, numerical conventions and all report sections. Long tables keep keyboard-scrollable regions and expand/collapse controls. CSV and print include rows beyond the on-screen limit. The report result remains a direct child of `#content`, preserving the existing print stylesheet contract.

Closing uses fresh current-day metadata. A day already closed by another operator is displayed as a saved closing snapshot rather than an editable close form. Refresh preserves the physical drawer count and explanation but clears the final confirmation. Stale figures disable resubmission until an explicit refresh; the table-related closing shortcut opens the table workspace. Saved closing snapshots and their integrity checks remain protected.

## 6. Verification evidence and limits

The final control inventory mounts all 44 available navigation views across six roles and additional public/owner states: 104 mounted states (103 unique role/view names), 2,649 button instances, 361 field instances, 117 select/datalist instances and 129 recorded interactions. The audit reports zero control errors, execution failures or runtime errors. Repeated controls are counted as instances; this is not a claim that every mutation or state combination was executed. Full records and fixture limitations are in `tests/control-inventory-v072-results.json`.

The focused results available for this review are:

| Result file | Passed / failed | Main evidence |
| --- | ---: | --- |
| `tests/workspace-ux-v072-results.json` | 27 / 0 | Flavor picker, POS, tables, kitchen polling, payment controls, receipt settings and closing interactions. |
| `tests/auth-ux-v072-results.json` | 13 / 0 | Link recovery, profile conflicts, security disclosures and staff access controls. |
| `tests/inventory-reports-v072-results.json` | 13 / 0 | Eleven DOM/runtime cases, one report/CSV formatter case and one disposable expiry-filter service regression. |
| `tests/unli-portions-v072-results.json` | 19 / 0 | Portion rules, group limits, eligibility, atomic rejection, historical handling and replay. |
| `tests/closing-preview-v072-results.json` | 6 / 0 | Current closing state, stale ledger rejection and immutable saved snapshots. |
| `tests/discount-review-access-v072-results.json` | 11 / 0 | Requester scope, independent approval, access rechecks and protected evidence boundaries. |

These results use synthetic HTTP responses, actual JavaScript modules and/or disposable PHP fixtures. The individual result files record the executed cases; source-review coverage is broader than that execution set. Several DOM suites also record source hashes. Syntax and focused service checks supplement these interaction checks.

**Remaining validation:** actual browser rendering, touch behavior on the café's tablets, on-screen keyboard interactions, printed/PDF page layout, physical receipt printing, live email-link delivery and a real merchant payment workflow have not been validated in this review. Responsive and focus styles were inspected in source; that is not evidence of a completed device or pixel-level visual pass.
