# Fresh system review — EC-IPOMS v0.7.8

Review date: **5 December 2026**, Asia/Manila.

The review used the deployed site as an existing Business Owner, inspected the application source, reproduced defects in isolated fixtures, and corrected the confirmed issues in this release. The deployed frontend assets matched v0.7.6. This source update includes v0.7.7's design changes and the additional v0.7.8 corrections; it has **not** been installed on the hosting Mac by this review.

## Findings and corrections

Priority indicates the consequence observed or reproduced, not a claim that every possible failure has been found.

| Priority | Finding | Result in v0.7.8 | Evidence |
| --- | --- | --- | --- |
| High | Editing first flavors after an interrupted order save could discard the original submission key. Retrying could then create a duplicate of an already committed order. | Table, kitchen-note and first-flavor edits are blocked while saving or reconciling an uncertain save. The same key is retained for retry. | Transaction recovery regression with a lost response and attempted flavor edit. |
| High | A payment could succeed but leave the unpaid screen visible if loading its customer copy failed. | The payment number and saved outcome render before later reads. A failed copy offers a read retry, without another payment collection. | Injected post-payment read failure, access revocation and stale-response cases. |
| High | Saving an order and then failing to load its detail page left no useful confirmation. | The saved order number and **Open saved order** action remain available. | Successful POST followed by failing detail GET. |
| High | Filtering tables during a pending serving action recreated an enabled action button. | Busy state applies to the table region and handler; filtering cannot submit another action. | Delayed serving request and filter/rerender regression. |
| Medium | A committed table serving or release looked unsuccessful if the subsequent refresh failed. | Preserve the acknowledged result and display a refresh warning. Replaying an old visit requires fresh occupancy data before offering a new table order. | Serving, release and reused-table replay cases. |
| Medium | A saved or removed payment QR could leave the obsolete image and editable old form visible after refresh failure. | Clear the old preview, state that the change was saved, lock stale edits, and offer **Reload saved QR**. | Actual QR module with failing follow-up GET. |
| Required change | New-password rules and hints still used the older 15–64 range. | Enforce **6–15 characters** across all new-password flows. Existing longer credentials continue to work for sign-in and current-password confirmation. | PHP and DOM boundary checks for owner setup, employee activation, new-owner invitations, reset and account password change. |
| Medium | Password normalization, blank handling and HTML length limits could disagree for Unicode input. | Browser and server count NFC-normalized Unicode code points, agree on blank values and confirmation, and avoid truncating valid input. | Accented, decomposed, emoji, nonbreaking-space and boundary cases. |
| Medium | A missing password blocklist was reported as an invalid password. | Preserve the service-unavailable error rather than blaming the entered password. | Missing-blocklist service regression. |
| Medium | Human account fields used character limits in the UI but UTF-8 byte limits on the server; pasted phone whitespace could pass the UI and fail the server. | Account-only normalized character limits and consistent trimming cover names, optional contacts and owner-action reasons. Shared operational input behavior is preserved. | Actual registration, invited-owner, profile and owner-action services; DOM checks; stale profile and privacy tests. |
| Medium | The kitchen's **Active Unli diners** shortcut could inherit a hidden filter from a previously selected table. | General kitchen navigation clears the filter; a table-specific view names its scope and offers all diners. | Table-filter then kitchen-shortcut regression. |
| Medium | Moving an open phone cart to desktop could leave the menu inert while hiding the cart close control. | Leaving the phone breakpoint clears the cart-sheet mode and restores desktop interaction. | Actual DOM with simulated breakpoint transitions. |
| Medium | Quantity changes replaced the focused control, disrupting keyboard use. | Restore focus to the corresponding quantity control or a sensible next control when a line disappears. | Keyboard focus and final-line removal checks. |
| Medium | Cart increment controls exceeded the server's 1,000 quantity limit. | Enforce the same per-line limit and show a clear hint. | Add/increment boundary cases. |
| Medium | Stock waste opened a dialog with the previous batch quantity after refreshing the item total. | Resolve the chosen batch from the latest response before showing its remaining stock or validating waste. | Fresh batch reduced from 12 to 2; attempted 3-piece waste is blocked. |
| Medium | Seven-day expiry warnings mixed Manila's current date with a UTC cutoff. | Use Manila calendar dates for both boundaries. | Today, day 7, day 8 and Manila midnight cases. |
| Medium | Staff activity omitted current purchasing and catalog events. | Include the actual event names emitted by those services, retaining appropriate actor, reference and summary fields. | Actual request/review/order/receiving and catalog service operations. |
| Medium | Owner configuration and individual diner end events were absent from relevant activity reports. | Include owner-authorized QR/receipt changes and diner completion/expiry. Preserve role restrictions and exclude private contacts, secrets and diner display names. | Owner/Lead scope and privacy assertions. |
| Minor | Historical financial and stock timestamps omitted the year; the header and invitation dates could use the viewer's timezone. | Use explicit Manila time and include years where historical records need them. | New-year UTC/Manila boundary and stock-history cases. |
| Minor | Paid records said **Amount due**, readiness confirmations said **Start preparing**, and several navigation icons were generic squares. | Use **Order total**, action-specific confirmation text and intentional Tables, Receipt settings and QR icons. | Shared workspace and rendering contracts. |
| Minor | Report Card/owner role labels differed from the rest of the application. | Display **Card** and **Business Owner** consistently, without altering CSV values or non-owner administrator authority. | Report service options and DOM selector assertions. |
| Minor | Order search depended on a click-only button and native validation; date-range errors used quantity wording. | Submit through the shared inline-validation path; dates use earlier/later wording. | Search/form and date-validation checks. |
| Minor | Inventory Viewers were told to add records they cannot create; navigation expansion state could remain stale after resize. | Give role-appropriate empty-state guidance and reset expanded state when the drawer closes. | Read-only role and breakpoint checks. |

## Design review

The six active stylesheets were checked together for parsing, selectors, cascade, responsive rules, focus/disabled/hidden states, forms, tables and printing contracts. The release retains v0.7.7's structured staff approval cards, grouped employee details, owner records, operational dialogs, report sections and payment settings.

The live owner walkthrough opened every main operational/settings section: Overview, Point of sale, Order history, Tables & dining, Kitchen queue, Inventory, Menu, Leftover charges, Approvals, Reports & closing, Payment corrections, Staff access, Receipt settings, GCash QR and My account. Relevant tabs and selected dialogs were inspected. Mutation buttons were not submitted against live business data. Sign-out and every possible state of every control were not independently clicked on the deployed system.

The live flavor picker was exercised only in an unsaved cart: one selected flavor produced 3 pieces; a second completed the one-person 6-piece first serving and disabled other choices. The dialog was cancelled and the temporary cart cleared. No order or payment was saved.

The supplied receiving QR loaded at its original 497 × 493 dimensions, and its enlarged view was inspected. Displaying it is not evidence that a phone scan or a money transfer was completed.

## Deployment and data findings

| Observation | What it means / next action |
| --- | --- |
| The seven observed frontend asset hashes match v0.7.6. | Apply this complete release on the existing host, then reload old tabs. The visible old employee-card layout does not establish that v0.7.7 failed to render; those assets were not deployed there. |
| The demonstration owner is attached to an example `.test` mailbox. | Before an evaluator tests real email recovery, use a real reachable mailbox through the normal account/email or owner-invitation workflow, and verify mail delivery. No credential or email change was made during this audit. |
| Many stock items have no expiry policy configured; an existing balance needs batch details. | Configure real expiry policy and enter actual batch/expiry details from received supplies. Do not invent dates to make the screen look complete. The application marks the missing data explicitly. |
| The live catalog includes demonstration-style custom flavor names. | Review those names in Menu before a formal presentation. This release does not silently rename or delete user-created catalog records. |
| No business day was open during the walkthrough. | Empty current-day reports and inactive kitchen queues are expected in that state. Populated, write-heavy paths were exercised with disposable service/DOM fixtures. |

## Coverage and limits

[Verification](VERIFICATION_v0.7.8.md) records the final combined gate, exact source fingerprint and counts. Individual reviewer totals overlap; they must not be summed as unique tests. The [operational coverage matrix](qa/v0.7.8/operations-coverage-matrix.md) names reviewed and unreviewed portions rather than claiming a complete formal certification.

Live observations concern the older deployed frontend in a desktop Chrome session. The corrected v0.7.8 source was exercised through real PHP services using SQLite, actual JavaScript modules using jsdom, and stylesheet/source contracts. These checks do not certify native phone/tablet layout, touch behavior, assistive technology, MySQL locking, physical printing, real inbox delivery or receipt of money.

No live owner/employee approval, password change, payment, stock change, purchase request, table release, catalog save, business-day change or external message was submitted. The login may create normal session/audit activity. No GitHub connector or remote push was used. The original course SDD and its corrected clickable Table of Contents are retained unchanged; see the [v0.7.8 SDD change note](SDD_CHANGE_NOTE_v0.7.8.md).

## Host acceptance after updating

Use [UPDATING_v0.7.8.md](../UPDATING_v0.7.8.md) for the data-preserving update. After completion, verify the existing accounts and records, the revised employee approval layout, all intended devices and the supplied/saved QR. Use the separate evaluation installation for write-heavy boundary tests. Check a real email-link delivery before the teacher attempts registration or recovery.
