# EC-IPOMS v0.7.1 — supplied QR and interface review

This release includes the owner's supplied receiving QR, improves the main staff workflows, and corrects the existing-installation updater. It carries forward the account, role, table, kitchen, inventory and report features introduced in v0.7.0. There is no new schema migration after `012_table_service`.

Use [UPDATING_v0.7.1.md](../UPDATING_v0.7.1.md) for the existing Mac or Windows Docker installation. Use the fresh setup guide only for an empty installation. Existing accounts, database records, keys, Docker volumes and the saved remote identity are retained by the update procedure.

## The supplied payment QR

The exact WebP image supplied on 25 November 2026 is included under `config/payment-qr/`. Checkout displays it automatically when no saved owner setting takes priority. The masked recipient name is read from the supplied QR payload; the application does not guess the full name.

The image decoded locally and its payload checksum matched. No fixed amount is embedded, so checkout displays the amount due and customers enter that amount in their payment app. The image bytes are unchanged. **Enlarge QR** opens a larger view without losing the cashier's payment draft, and closing that view returns focus to the original button.

The owner can still replace the image or edit its recipient label in **GCash QR**. A saved replacement has priority. Removal stays removed after an update, including an older v0.7.0 removal recorded in the audit history. Changes remain restricted to an owner with a recent password confirmation and record that actual owner in the audit trail.

Before customer use, scan the image in the intended payment app and confirm that it opens the intended receiving account. Local decoding is not a live-account or payment-provider check. Staff must still verify actual receipt and record the transaction reference before confirming payment.

## Account and staff screens

- Login, registration, recovery and account forms use matching inline errors and move focus to the field needing attention. General failures have a readable error summary.
- Pending submissions lock their controls and show the operation in progress. Back, resend and repeated-submit races are prevented. Revealed passwords are masked during submission.
- Non-secret registration details survive an edit/back action. Passwords are not retained after leaving the password page.
- My Account groups optional emergency details together. Password, PIN and email changes sit in separate expandable sections so the profile is easier to scan.
- Staff access opens on waiting approvals when any exist. Search, status counts, requested-role labels and concise role descriptions help the owner make the correct access decision.
- Saving one employee preserves unfinished role choices on other employee cards. Conflicts retain the draft for review. Reauthentication does not silently replay an access change.
- A successful password change returns to sign-in with its completion message, including when the prior workspace has already been cleared.

The existing five-minute, single-use email-link lifecycle, owner approval of employee access, first-owner mailbox restriction and role boundaries remain in place. Password creation remains 15–64 characters for password-only login; this release does not change stored passwords.

## POS, tables and kitchen

The first-serving flavor selector now shows how many pieces remain, when the batch is complete, and when the quantity is invalid. The increase/decrease controls reflect their limits. **Split evenly** applies to flavors the user has selected, and **Clear selection** resets the batch deliberately. No arbitrary flavors are chosen by a split action.

Menu cards retain their sample descriptions and serving sizes. The unnecessary tall decorative strip was removed to keep the item name, description and price together. Service cards wrap long labels and actions more predictably. Mobile inputs use a readable size, and shared navigation provides a skip link, current-page indication, and focused page headings after a screen change.

Imported application modules use the current release query string, while the page continues to use content hashes for its direct script and stylesheet URLs. Reopening the updated app therefore requests the current account, inventory, reports, service and payment modules instead of keeping an older cached import.

Shared operation dialogs preserve their drafts, prevent edits while a request is pending, focus server-provided field errors, and keep existing help-text associations. Enlarging the payment QR does not close the transaction dialog. Stock-only roles see **Inventory reports** instead of a label referring to business-day closing.

Regular and Unli orders continue to join the same table visit. Additional orders do not reset existing diner timers. Kitchen tickets and first batches/refills retain staff attribution; table release still checks unpaid orders, unfinished preparation, active service and unresolved charges.

## Inventory and reports

Quantity and cost fields explain their units and precision. Errors appear beside the relevant field. Required expiry is explicit, while items configured without expiry avoid irrelevant date controls. For a partial purchase delivery, a line left at zero does not require batch/expiry details; entering a positive quantity reveals its applicable fields. Purchase drafts show a live estimated total and flag duplicate items.

A successful stock write followed by a failed refresh is now reported as **saved, refresh needed**, rather than inviting a duplicate submission. An uncertain count submission retains the same payload and submission key for a safe retry. Inventory tabs support keyboard navigation, and small-screen tables have labeled card styles.

Report generation locks the filters while it runs. Changing a filter marks the displayed result as the previous result until regeneration. Failed generation preserves the entered filters and the prior report with an explanation. Business-day loading can fail and retry independently. Large result tables have named scrollable regions, row counts and expand/collapse controls; CSV and print include all rows and sections. Historical balances remain separate from current expiry and reorder snapshots.

## Corrected updater

The updater reads the release from `VERSION` for both its messages and completion record. Its backup manifest binds the snapshot to that release, so changing the source release during an update is rejected.

Saved remote profiles no longer fail solely because a retired local controls marker remains. The recorded remote manifest determines which profiles are needed. The updater also checks the existing tunnel container and its original state volume before stopping writers or migrating.

The concrete Mac procedure uses the existing `~/Documents/EC-IPOMS-v0.6.3` folder and overlays the new source from `~/Downloads/EC-IPOMS-v0.7.1`, retaining private files and volumes. The folder name may remain v0.6.3 while the source inside it is v0.7.1. The same saved remote address is reused.

## Review scope

See [UI/UX review](UI_UX_REVIEW_v0.7.1.md) and [verification](VERIFICATION_v0.7.1.md). The automated interaction checks execute the actual frontend modules with synthetic responses. They do not prove browser rendering or physical-device behavior. The available cloud browser could not reach the local preview, and its error-page observation was blocked by browser policy; no alternate browser workaround was used. Docker/MySQL execution, SMTP inbox delivery, the real receiving account and the user's devices remain host checks.
