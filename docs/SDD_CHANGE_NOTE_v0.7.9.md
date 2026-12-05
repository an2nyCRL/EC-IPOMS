# SDD change note — EC-IPOMS v0.7.9

The supplied `docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx` remains the course document with the user's corrected, clickable Table of Contents. Its template, heading numbering, dot leaders, page-number alignment, bookmarks and contents links have not been changed in this release.

This note records the behavior that supersedes the older document. It is not a replacement SDD or a new document template.

| Area | Current v0.7.9 behavior |
| --- | --- |
| Password creation | New passwords contain 6–15 characters after NFC normalization. The same requirement is applied to owner setup, employee activation, new-owner invitation acceptance, resets and account password changes. Common blocked passwords remain rejected. |
| Existing credentials | Existing longer passwords continue to work for sign-in and current-password confirmation. An update does not force a password change or reset accounts. |
| Order retry | An order whose save outcome is uncertain retains its original submission key. Table, kitchen-note and first-flavor editing cannot create a second order during recovery. |
| Successful payments | A committed payment stays visibly recorded even if fetching its customer copy or related records fails. The interface offers a read retry instead of another payment action. |
| Table and stock updates | Saved service/stock actions retain a truthful outcome if a follow-up refresh fails. Pending table actions cannot be submitted again by changing filters. |
| Reports | Staff activity includes the actual purchasing and catalog event names, authorized owner configuration changes, and diner completion/expiry events. Private contact and security values are excluded. |
| Dates and interaction | Café calendar boundaries use Asia/Manila consistently. Mobile navigation/cart transitions and keyboard quantity controls preserve usable focus and state. |
| Database and owner workflow | No new schema migration is introduced. Controlled first-owner setup, subsequent owner invitations, employee role approval and the last-owner safeguard remain in force. |

The v0.7.9 classroom inventory loader adds optional fictional records through the existing inventory and purchasing services. It does not change the schema or normal inventory/owner workflows. See [Teacher walkthrough](TEACHER_WALKTHROUGH_v0.7.9.md) for its deliberate demo scope.

See [the v0.7.8 audit](AUDIT_v0.7.8.md) and [verification](VERIFICATION_v0.7.9.md) for precise evidence and limitations. Do not submit the unchanged v0.7.6 document by itself as though its older password references already describe v0.7.9.
