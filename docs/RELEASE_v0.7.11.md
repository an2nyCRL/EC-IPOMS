# EC-IPOMS v0.7.11

This release provides a dedicated classroom account for every supported role and publishes the matching login information in the repository README and [teacher account guide](TEACHER_ACCOUNTS_v0.7.11.md).

The six roles are Business Owner, Lead Operator, Cashier, Kitchen Staff, Inventory Staff and Inventory Viewer. Each has a separate username and initial password. The existing `demoowner`, its private password and all other existing accounts remain intact.

## Enable the accounts on the classroom host

First apply the [v0.7.11 update](../UPDATING_v0.7.11.md) to the existing installation. After the update completes and the app is running, use this command on the hosting Mac:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-teacher-accounts.sh
```

Running this command explicitly enables the six published classroom logins. Ordinary updates, public page requests and account sign-ins do not create them. The command needs an existing usable owner, development configuration and both configured/effective demo billing. It takes no owner username or password argument.

The launcher selects the saved `ec-ipoms-fresh-063` project and its already running application container, checks the application version, and invokes the local account-setup command. It does not create replacement databases or change service lifecycle. A separate completed owner demo can be selected with `--owner-demo` and an optional `--name`; it never silently falls back to the current café.

## What the accounts demonstrate

The teacher can sign in through the normal Username and Password form and immediately compare the six ordinary role workspaces. The cashier cannot access inventory management, the kitchen account does not receive financial values, and the Inventory Viewer cannot write stock or approve deliveries. The dedicated owner has the usual owner capabilities wherever the installation's ownership setup permits them.

These are explicitly synthetic, preapproved teaching identities. Setup stores normal password hashes and creates no authentication sessions, terminal PINs or email messages. Their synthetic addresses do not demonstrate inbox verification. Use a separately registered real-mailbox account for registration, password recovery and password-change exercises.

First-owner setup remains a genuine independent workflow. Teacher setup neither claims nor seals an empty installation. In an original unsealed legacy showcase, owner invitation/removal actions retain their existing first-owner prerequisite. Use the separate owner demonstration after genuine registration for those exercises; do not change the bootstrap marker or delete the original owner.

Accounts share the same café records. The existing v0.7.10 automatic inventory preparation supplies the classroom samples, and every inventory-authorized teacher account sees those records. Creating a role login does not create another stock balance. Actions are attributed to the signed-in account; two people sharing one role login cannot be distinguished as individuals in the audit history.

## Existing data and later edits are retained

Setup creates all six accounts in one transaction under the installation lock. If a reserved username or email already belongs to another record, setup stops without taking it over or replacing its password. Partial account creation rolls back on failure.

A versioned setup record retains the six original staff IDs. A later setup run reports current usernames, roles, statuses and whether the published initial password still applies. It does not reset changed passwords, restore roles, reactivate inactive staff or erase test activity. The initial passwords are displayed on first creation and documented in the guide; changed passwords are not recovered or printed.

The creation event and roster identify the operation as explicit classroom preparation. The stored roster and audit event contain no plaintext passwords. The source fixture and teacher documentation deliberately contain the public demo credentials requested for evaluation.

## Access restriction and cleanup

The six teacher identities are identified by their original staff IDs. Changing a display name, username or email does not turn one into a production account. Password login, existing sessions and operational permission checks refuse them outside the supported development/demo configuration or when the effective saved billing profile ceases to be demo.

Owner availability checks also exclude a teacher owner that cannot use the current environment. Such an account cannot satisfy last-owner protection or authorize an owner-invitation acceptance after its access becomes unavailable. Ordinary non-teacher accounts keep their existing access rules.

After evaluation, disable the prepared teacher identities with:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-teacher-accounts.sh --disable
```

Another usable owner outside the teacher-account set must remain. Disable revokes those accounts' access and retains their IDs and history. Repeating setup does not undo it. Any later reactivation through the normal owner interface is an explicit owner action.

## Documentation and retained behavior

The README contains the login table directly, plus a role-specific evaluation checklist. The [teacher account guide](TEACHER_ACCOUNTS_v0.7.11.md) explains initial/repeated setup, logins, role exercises, real email tests and disabling access. The [user guide](USER_GUIDE_v0.7.11.md), [walkthrough](TEACHER_WALKTHROUGH_v0.7.11.md) and [Terminal Git guide](GITHUB_UPLOAD_v0.7.11.md) are aligned with those instructions.

The continuous inventory search fix and automatic classroom sample behavior from v0.7.10 remain. Existing v0.7.9 samples and subsequent edits remain intact. New passwords still use the required 6–15-character policy. Email links, owner registration and the normal staff approval workflow retain their existing rules.

No database migration or frontend change is added. The supplied QR, existing updater scripts and corrected course SDD are unchanged. The SDD retains the supplied format and clickable Table of Contents; [the current change note](SDD_CHANGE_NOTE_v0.7.11.md) records the teacher-account addition separately.

## Verification and deployment status

See [verification](VERIFICATION_v0.7.11.md) for the actual acceptance results, runtime comparison and package checks. The new scenarios exercise normal logins and role operations, preservation, collisions, rollback, replay, disabled access and concurrent setup through isolated services. The launcher is checked against simulated Docker state with real PHP profile validation.

The source release is prepared for the user's host. This work has not applied it to the deployed URL or created accounts in that running database. Apply the update and run the explicit setup command before giving the teacher the published credentials. Native host operation, real inbox delivery and browser/device acceptance are checked on the intended installation.
