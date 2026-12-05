# EC-IPOMS v0.7.8

This release implements the requested **6–15-character new-password range** and corrections found in a fresh source, UI and deployed-system review.

The most consequential fixes prevent duplicate or misleading actions during interrupted order, payment, table-service and QR workflows. A successful write remains visibly successful if a later read fails. An uncertain order retains its original submission key. Saved records can be reopened without repeating their creation or payment.

Accounts now apply matching Unicode character limits and normalized input rules. Existing longer passwords remain valid for sign-in and current-password confirmation; choosing a new password uses 6–15 characters. Owner setup, subsequent owner invitations, employee approval, rate limits, common-password rejection, password hashing and five-minute email links remain in effect. SMS remains retired.

Interface refinements include quantity focus, phone-to-desktop cart transitions, table-filter disclosure, history search submission, year/Manila timestamps, sensible date errors, accurate paid-order labels, action-specific readiness copy, intentional navigation icons and role-appropriate inventory messages. The v0.7.7 approval-card and operational layout improvements are included.

Inventory now uses a consistent Manila seven-day expiry boundary and fresh selected-batch quantities after reload. Reports include the actual purchasing/catalog events, authorized owner configuration activity and diner completion/expiry, with appropriate privacy and role scoping.

No new schema migration is introduced. The receiving QR and corrected v0.7.6 SDD are unchanged. A separate [SDD change note](SDD_CHANGE_NOTE_v0.7.8.md) records the new password rule without reformatting the course document.

## Read next

- [Detailed audit](AUDIT_v0.7.8.md)
- [Verification and remaining limits](VERIFICATION_v0.7.8.md)
- [Update the current installation](../UPDATING_v0.7.8.md)
- [Manage Business Owner accounts](OWNER_ACCOUNTS_v0.7.8.md)
- [Manual GitHub upload](GITHUB_UPLOAD_v0.7.8.md)

The live URL was reviewed as an existing owner. Its frontend assets matched v0.7.6 at review time. This ZIP does not by itself update the hosting Mac or publish a GitHub commit.
