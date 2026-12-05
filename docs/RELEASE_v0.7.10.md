# EC-IPOMS v0.7.10

This release fixes continuous typing in **Inventory → Stock**, prepares classroom inventory automatically, and expands the repository's instructions for teachers and operators. Use the complete source archive and the [existing-installation update guide](../UPDATING_v0.7.10.md).

## Inventory search keeps its input

Typing previously rebuilt the inventory workspace and replaced the search input. Restoring focus to a replacement control did not reliably preserve continuous typing, selection or an on-screen keyboard.

Filtering now replaces only the stock results. The existing toolbar and search input remain connected. Typing, editing in the middle, selecting text, pasting, clearing and composition input retain the same field. A refresh also keeps the toolbar, and its delayed completion respects the control the user most recently focused. The search still filters immediately and returns to page one.

The corrected JavaScript imports use the new release version. After updating, reload existing tabs so they load the corrected source. The release does not change the stylesheets.

## Classroom stock is prepared automatically

The normal demo update calls `prepare-cafe`, which now prepares the sample inventory when a usable existing Business Owner is available. There is no required manual sample-loading command and no owner-username argument.

On a fresh classroom installation, first-owner setup still begins with no account and no opening stock. The intended owner completes the existing email registration process and signs in. After that successful password sign-in, the system prepares the samples before returning the normal signed-in response. No employee account or public read request can initiate sample preparation.

The dataset contains seven clearly labeled Sample items, two fictional suppliers, nine stock batches and two purchase orders. It includes low stock, expiry, expired stock and partial delivery examples. Details and exercises are in the [teacher walkthrough](TEACHER_WALKTHROUGH_v0.7.10.md). The records belong to the café and are visible to every inventory-authorized role; a username does not select a separate inventory.

The existing v0.7.9 load marker is preserved. If that version's samples were already loaded, this update retains their IDs, original expiry dates, quantities and subsequent classroom actions. Signing in or updating again does not replenish consumed stock, duplicate purchase orders or undo edits. Samples are real records in the chosen classroom database and appear in its reports.

Automatic preparation requires a development/demo installation and a saved demo billing profile. Production or non-demo billing configurations are skipped. A usable existing owner provides the audit identity; the setup manifest and final setup event explicitly identify the operation as automatic classroom preparation. No owner, login session or verification state is fabricated by the sample loader. Subsequent stock actions identify their actual executing staff member.

## Failure behavior

Sample preparation runs in its own transaction after normal owner authentication commits. If it fails during sign-in, partial sample writes roll back and the owner remains signed in. The workspace shows a short pending notice; a later owner sign-in retries. The response does not include internal exception details.

The normal updater treats a preparation failure as an upgrade error and stops at that phase after its verified backup. Follow the recovery section of the update guide before restarting services. The update does not conceal a failed preparation behind a successful completion message.

## Documentation for the teacher and team

The repository [README](../README.md) now directly includes account access instructions, six role descriptions, a normal café workflow and a 13-row evaluation checklist. It links to these detailed guides:

- [User guide](USER_GUIDE_v0.7.10.md): normal operations, prerequisites, buttons and expected outcomes.
- [Teacher walkthrough](TEACHER_WALKTHROUGH_v0.7.10.md): sample values and practical evaluation exercises.
- [Owner accounts](OWNER_ACCOUNTS_v0.7.10.md): first-owner setup, additional-owner invitations and removing owner access while preserving another usable owner.
- [Separate owner demonstration](OWNER_DEMO_v0.7.10.md): demonstrate first-owner creation without deleting the existing café owner.
- [Terminal Git upload](GITHUB_UPLOAD_v0.7.10.md): clone, copy clean source, review, commit and push from Terminal.

No shared passwords are published. A teacher can receive a personal owner invitation, or register an employee account for owner approval. The Git upload is performed by the user; generating this archive does not upload or deploy it.

## Existing behavior retained

New passwords remain **6–15 characters** for this classroom project's requirement, while existing longer passwords still work for login and current-password confirmation. Registration and recovery remain email-only, with five-minute links. Owner protection, role permissions, the three-piece flavor selection and the existing café workflows remain in place.

There are no new database migrations in v0.7.10. The supplied QR image and the corrected course SDD are retained byte for byte. The SDD's supplied format and clickable Table of Contents have not been reformatted; [the current change note](SDD_CHANGE_NOTE_v0.7.10.md) records the new behavior separately.

The two updater scripts only receive a correction to help text pointing to the current release guide. Their backup, migration, restart and recovery sequencing is unchanged.

## Verification and host acceptance

The original search problem was reproduced before the fix. Current focused checks cover the actual connected input, caret/selection, composition and delayed focus, automatic preparation through actual CLI and login dispatch, preserved older samples, authorization, transaction rollback and shared stock. Relevant inventory, account, password and asset regressions are included. See [verification](VERIFICATION_v0.7.10.md) for measured results and exact-source evidence.

The release is prepared for the user's existing Mac installation; it has not been applied to that host by this work. After following the update guide, verify continuous typing in the actual browser, confirm existing records and sample visibility, then perform the teacher's selected account/workflow exercises. Real Docker/MySQL operation, inbox delivery, external access and native tablet behavior are host acceptance steps.
