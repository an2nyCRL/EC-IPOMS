# Business Owner accounts — EC-IPOMS v0.7.11

EC-IPOMS supports several individual Business Owner accounts for the same café. Each ordinary user signs in with their own username and password, and actions remain attached to that staff identity. The shared classroom logins identify their role accounts; they cannot distinguish multiple people sharing one login.

The first owner is created through a locally configured email address. After setup, an existing owner grants additional owner access through an email invitation. Employee self-registration always requires an owner's approval of an employee role.

## Published teacher owner account

For role evaluation, v0.7.11 provides the dedicated username `teacherowner` with the initial password `OwnerDemo26!`, alongside five employee-role fixtures. These become available only after the host deliberately runs `sh setup-teacher-accounts.sh` on a supported classroom installation with a usable owner already present. The existing `demoowner` and its private password are preserved.

The published teacher owner has full owner permissions within the selected demo café. It is a synthetic preapproved fixture with a non-deliverable example email address. Its creation does not demonstrate first-owner registration, email verification or acceptance of an owner invitation. Use a real mailbox for the workflows below. An older showcase using the original `demoowner` may still require genuine first-owner setup before owner invitations/removal become available. If that message appears, perform the owner-administration demonstration in the separate owner demo after its real first owner registers; the role fixtures do not change the existing ownership setup state. [Teacher accounts](TEACHER_ACCOUNTS_v0.7.11.md) contains all six logins, setup, role checks and the disable command.

## Choose the right starting point

| Your situation | What to do |
| --- | --- |
| The teacher needs an owner login for operational evaluation | Prepare the dedicated teacher accounts, then use `teacherowner`; keep the existing owner account. |
| The café already has a working Business Owner and genuine first-owner setup is complete | Sign in with that account. Open **Staff access → Owners → Invite owner** to add another owner. |
| An older `demoowner` showcase asks for first-owner setup in the Owners page | Keep that showcase intact and demonstrate invitations/removal in the separate owner demo after its genuine first owner registers. |
| You are installing a new, empty café system | Select the intended owner's mailbox during installation, then use **Set up Business Owner account** on the homepage. |
| The teacher wants to demonstrate creation of the first owner | Use the [separate first-owner demo](OWNER_DEMO_v0.7.11.md). It starts with its own empty accounts and database. |
| An existing owner has forgotten their password | Choose **Forgot your password?** on the sign-in page and request an email reset link. |
| An owner should stop using the system | Use **Change to employee** or **Deactivate account**, with another active, verified owner remaining. |

Updating the application preserves existing owner accounts, passwords, employee roles and the completed first-owner setup. The update does not create a replacement owner. The separate, explicit teacher-account command adds its dedicated demo owner only after a usable owner already exists. Classroom inventory is shared across all inventory-authorized roles; an owner username identifies an action's recorder, not a private stock list. The v0.7.11 demo update prepares samples automatically, preserving any samples already loaded in v0.7.9.

## 1. Create the first owner of a new installation

The person setting up the installation supplies the owner's email address locally. The normal fresh-install and owner-demo launchers pass that address to the application's `configure-owner` command. The setting is `BOOTSTRAP_OWNER_EMAIL` in the installation's private configuration.

Selecting this mailbox does not create an account or send a registration email. It determines which mailbox may complete first-owner setup.

The homepage shows **Set up Business Owner account** only when all three conditions are true:

- A valid first-owner email address is configured.
- First-owner setup has not been completed.
- No Business Owner record already exists.

Complete setup as follows:

1. Open the installation's homepage and choose **Set up Business Owner account**.
2. Enter **Full name**, **Username**, and the exact **Email address** selected during installation.
3. Select **Send verification link**.
4. Open the latest email link and complete the password form within its five-minute lifetime. Opening a link does not extend that time.
5. Enter **Password** and **Confirm password**, then submit the form. New passwords must contain **6–15 characters**. Common blocked passwords are rejected. The page offers an eye button to check what you typed. This limit applies when choosing a new password; an existing longer password remains usable for sign-in and confirmation.
6. Return to sign-in and use the new username and password. In a supported classroom demo, this successful owner sign-in automatically prepares the shared sample inventory if it has not already been prepared.

The account becomes an active Business Owner only when the final form succeeds. The system then closes first-owner setup. Entering some other email address on the public form does not grant owner access or redirect the owner's verification link to that address.

If the setup button is absent from an existing café, that is usually expected: the first owner already exists or setup has been sealed. Deactivating an owner does not reopen the public setup route. Use the existing account, its password-reset flow, or an invitation from another owner.

Real email delivery requires working SMTP settings and a running mail worker. A successful request means the application accepted or queued the request; it does not establish that the email reached the inbox.

## 2. Add another Business Owner

This workflow requires completed genuine first-owner setup. If an older showcase asks to complete that setup, use the separate registered-owner demo for this exercise.

1. Sign in as an existing Business Owner.
2. Open **Staff access**, then select **Owners**.
3. Choose **Invite owner**.
4. Enter **Owner's email address** and **Reason for this change**.
5. Select **I trust this person with full Business Owner access.**
6. Select **Send owner invitation**.
7. If prompted, confirm your current password. Review the retained form and submit it again. Password confirmation does not automatically repeat the invitation request.
8. Ask the recipient to open the latest invitation and finish acceptance within five minutes of the link being issued.

The recipient completes their own acceptance:

| Recipient | Required action | Result |
| --- | --- | --- |
| A person with a new email address | Enter their full name, an available username, password and matching confirmation; acknowledge the owner access | A new verified owner account is created. |
| An active, verified employee | Confirm their current password and acknowledge the owner access | Their existing account receives owner access. Their username, password, staff ID and history remain. |
| A pending, inactive, unavailable or already-owner account | The invitation is refused | Review that account through its existing workflow first. |

An unfinished employee registration can also prevent an invitation for that mailbox. Finish or review the employee registration before trying to grant owner access.

Each owner has full access to staff, sales, payments, inventory, reports and account/security settings for this café. The **Business Owner** role is absent from employee self-registration and from the employee role approval selector.

### Manage an invitation

The **Owners** section shows the recipient, invitation status, inviting owner, request time and link expiry.

- **Send a new link** replaces a pending invitation. Only the newest link can be used.
- **Invite again** starts a replacement invitation for an expired or otherwise closed invitation. Review and submit the reason and acknowledgment.
- **Revoke invitation** stops an unaccepted invitation from being used. The invitation remains in history.
- Accepted invitations remain in **Invitation history**; further access changes are made on the owner's account.

If the inviting owner's access changes, or the invited employee's bound account access changes, the earlier invitation may stop being valid. The recipient should request a new invitation from a remaining owner.

## 3. Remove owner access or stop sign-in

Open **Staff access → Owners** and find the person. Their card distinguishes the username, email address, account access and current status.

| Action | Use it when | Result |
| --- | --- | --- |
| **Change to employee** | The person will continue working with limited access | Choose an employee role. Owner access is removed and existing sessions end. An already inactive account stays inactive. |
| **Deactivate account** | The person should no longer sign in | Existing sessions end and sign-in is disabled. The account remains in history with its owner designation. |
| **Revoke invitation** | The person has not accepted the invitation | The invitation becomes unusable and no new owner access is granted. |

For an account change, choose the action, complete the role field if shown, explain the reason, acknowledge the consequence, and submit. Confirm your password when requested. If the record has changed since you opened it, load the latest details and review the action again.

**Another usable, active, verified Business Owner must remain.** An inactive, unverified, quarantined or incomplete owner account does not satisfy this protection. The last usable owner has an explanation on their card instead of a working removal action, and the server independently enforces the same rule.

An owner can step down or deactivate their own account when another usable owner remains. This signs them out. The feature preserves the staff identity, orders, payments and activity history; it does not physically delete the person's record.

To restore a deactivated owner later, a remaining owner first changes that account to an employee, then reactivates it from **Employees**, and finally sends a new owner invitation for the person to accept. There is no one-click owner restoration shortcut.

## 4. Approve employee accounts

Employees choose **Create employee account**, enter their name, username, email and requested role, then follow an email link to choose their password. Their verified registration enters **Waiting for approval**.

In **Staff access → Employees**:

1. Open **Waiting for approval** and find the registration. Search accepts the person's name, username or email.
2. Review the labeled identity details and **Requested role**.
3. Choose **Role to approve**. The explanation beneath the selector describes that role's work.
4. Select **Approve account**, or choose **Reject registration** if it should not receive access.

For active employees, change **Access role** and select **Save role**. For inactive employees, choose **Role on reactivation** and select **Reactivate account**. Private phone and emergency-contact details appear in a separate disclosure when they have been supplied. Optional contact information does not verify a phone number and does not trigger SMS.

## 5. Records, reports and scope

Owner setup, invitations, acceptance, revocation, owner removal/deactivation and employee access decisions are recorded with the executing staff identity. Owner-access decisions appear in the existing **Staff activity** report when a Business Owner generates it. Relevant reasons and role changes are retained. Private contact fields, passwords and email-link tokens are excluded from report exports.

Several owners can administer this one café. They are equally trusted administrators; the application does not designate one legal or billing owner above the others. An owner role is an application permission, not proof of legal business ownership.

Separate businesses, branch-specific stock and location-specific permissions would require an organization/location model and data isolation. Those features are not claimed by v0.7.11. Likewise, email-link acceptance is not mandatory multi-factor authentication at every sign-in.

## Implementation references

These instructions follow the current application code:

- [Account screens and labels](../public/assets/auth-v064.js).
- [First-owner setup and employee onboarding](../app/Security/Onboarding.php).
- [Owner invitation and last-owner checks](../app/Security/OwnerAccess.php).
- [Five-minute, single-use account links](../app/Security/MailProofs.php).
- [Local selection of the first-owner mailbox](../app/Tools/Installer.php).

For a classroom walkthrough from an empty account list, use [First-owner classroom demo — v0.7.11](OWNER_DEMO_v0.7.11.md).
