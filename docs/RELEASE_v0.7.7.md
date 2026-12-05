# EC-IPOMS v0.7.7 — Staff and operations layout update

Release date: **5 December 2026, Asia/Manila**.

This release fixes the staff approval screen's uncontained account details and applies the same clear hierarchy to account, order, inventory, report, kitchen and payment views. It is a complete source package for updating the existing installation.

## What changed

| Area | Updated behavior and presentation |
| --- | --- |
| Employee approval | The applicant's name and status head a bordered record. Username and email have labels. Requested/current access is separate from the role decision. Approve, reject, reactivate and deactivate controls remain within their relevant record. |
| Private staff details | Phone and emergency contacts use a readable label/value layout inside a disclosure. Long values wrap and narrow layouts stack fields. |
| Owner access | Owner identities share the account record layout. Invitations label the recipient, inviting owner, request time and expiry. Access-change forms and confirmations are grouped. |
| My Account | Profile fields and security disclosures use consistent surfaces, spacing, labels and action areas. |
| Overview and orders | Workspace shortcuts have descriptions. Order details label the recorder, time and table/takeaway service. Payment, pre-payment adjustments and cancellation are visually separated. |
| Change approvals | Reasons, proposed values, review history and optional technical evidence have distinct sections. Nested values remain readable instead of appearing as a flat list. |
| Inventory | Batch, purchase, receiving and count dialogs group record facts, item rows, expiry fields, notes and actions. Empty states, file inputs and optional sections have intentional layouts. |
| Reports | Report selection, date/staff filters, explanatory text, initial empty state, metadata, summary metrics and numeric table headings are consistent. Print styling remains available. |
| Tables and kitchen | Table and kitchen records label staff and time information. Kitchen item rows separate quantities from names/options. First-serving and refill rules remain intact. |
| GCash QR | Receiving-account details, original-image upload, preview and removal confirmation are grouped. The supplied receiving QR is unchanged. |
| Shared design | All six active stylesheets were reviewed. Layouts use the same restrained café palette, compact borders, explicit labels, consistent controls and responsive spacing. The repeated “ECLISSI WORKSPACE” page label was removed. |

Asset hashes and JavaScript import versions change with this release so a newly loaded page requests the new files.

## Account creation

An unclaimed installation exposes **Set up Business Owner account** only after the installer selects the intended owner email. That mailbox receives the five-minute, single-use email link. The recipient chooses and confirms a password and submits the form to activate the owner. Completing this setup closes the first-owner route.

For an installation that already has an owner, use **Staff access → Owners → Invite owner**. Multiple owners of the same café are supported. New recipients create their identity; an active verified employee accepts using their current password. Public employee registration never grants owner access.

Owners can change another owner to an employee or deactivate the account while another usable active verified owner remains. History is retained. Separate businesses and branch-specific data isolation are not implemented.

See [Owner accounts](OWNER_ACCOUNTS_v0.7.7.md) and the [separate first-owner demo](OWNER_DEMO_v0.7.7.md).

## Preserved content

The runtime comparison contains **201 files: 14 presentation/version files changed and 187 files are byte-identical** to the corrected v0.7.6 handoff. Backend account rules, API behavior, all database files and deployment/update scripts are unchanged. There are no new migrations or account resets in this release.

The supplied GCash image and the corrected [v0.7.6 SDD](academic/EC-IPOMS_SDD_v0.7.6_Revised.docx), including its clickable Table of Contents, are included byte-for-byte. This maintenance release does not issue a new SDD or a new external RTM/RDM.

## Applying the update

Follow [UPDATING_v0.7.7.md](../UPDATING_v0.7.7.md). Extract the clean release separately, back up the existing source/configuration, overlay it with `ditto`, run the updater's preflight, then apply the update from the existing installation directory. The updater preserves the `ec-ipoms-fresh-063` database and saved profile and creates its own SQL backup before migration work.

Existing accounts continue to be used. First-owner demonstrations use a separate empty demo installation. No live café installation or GitHub repository was changed during preparation of this package.

## Verification

The current results and their limits are in [VERIFICATION_v0.7.7.md](VERIFICATION_v0.7.7.md). They include maintained interaction checks, all six stylesheet contracts, a control inventory across 104 states, 37 captured page/dialog states and static document previews at three widths.

Native browser and physical-device appearance were not verified here. The included document previews help inspect hierarchy and content but are not browser screenshots or proof of touch/scroll/focus behavior. Check the revised screens on the intended host after updating.
