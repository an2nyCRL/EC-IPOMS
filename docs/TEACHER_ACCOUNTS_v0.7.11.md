# Teacher accounts and passwords — EC-IPOMS v0.7.11

This release supplies one dedicated demo account for each of the six user types. The credentials below are intentionally published for classroom evaluation. They become usable **after the host applies v0.7.11 and runs the account-setup command**. This document does not mean the running website has already been updated or the accounts have already been created there.

Classroom URL: [EC-IPOMS](https://ec-ipoms-fresh-host.tail647e8c.ts.net/). Keep the hosting Mac, Docker and internet connection running during remote testing. For an isolated owner demo, use that demo's printed local address instead.

## 1. Create the teacher accounts on the existing classroom host

Apply [the v0.7.11 update](../UPDATING_v0.7.11.md) to the existing installation. Finish that update and confirm the normal system is running. Then run this in the hosting Mac's Terminal:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-teacher-accounts.sh
```

No owner username or password is required in this command. It selects an already usable owner for explicit local setup attribution. The selected installation must have development/demo configuration and a saved demo billing profile. It must already contain a usable owner outside the teacher-account set. The command cannot create the first owner or reopen first-owner setup.

The launcher uses the saved existing `ec-ipoms-fresh-063` project, including its remote profile. It requires the running app to match the release in that folder. It does not start, rebuild, stop, replace or reset Docker services. If it reports a missing profile, stopped app or version mismatch, correct that condition through the normal start/update instructions before retrying.

Setup creates exactly six new, preapproved synthetic accounts. It preserves the existing `demoowner`, every other staff account, their passwords, stock, orders, receipts and classroom edits. The account records are ordinary role-scoped staff identities; signing in uses the normal username/password verification and session rules. No terminal PIN, session token or email message is created by this setup.

## 2. Sign in using the role being tested

| Account type | Username | Initial password | Start with |
| --- | --- | --- | --- |
| Business Owner | `teacherowner` | `OwnerDemo26!` | Staff access, settings, reports and approvals; owner management after completed first-owner setup |
| Lead Operator | `teacherlead` | `LeadDemo26!` | Open the day, sales, tables, kitchen, inventory and closing |
| Cashier | `teachercashier` | `CashDemo26!` | Orders, payments, table visits and refill requests |
| Kitchen Staff | `teacherkitchen` | `KitchenDemo26!` | Preparation, first-serving handoff and refills |
| Inventory Staff | `teacherstock` | `StockDemo26!` | Suppliers, stock, batches, purchasing, counts and inventory reports |
| Inventory Viewer | `teacherviewer` | `ViewDemo26!` | Read stock, batches, purchasing and inventory reports |

Type passwords exactly as shown, including capitals and `!`. Use **Username** and **Password** on the sign-in page. No email verification step is needed to use these already prepared demo identities.

`teacherowner` is a new account with full owner authority over the selected demo café. Its published password does not reveal or replace the private password of `demoowner` or any other existing owner. Because the table is public, anyone with access to this enabled demo can use those same credentials. Keep this feature on classroom data and disable it when the evaluation is finished.

Older showcases that still use the original `demoowner` may not have completed genuine first-owner registration. The prepared role logins still support operational evaluation, but **Staff access → Owners** can require first-owner setup before invitations or owner removal. If that message appears, demonstrate those owner-administration exercises in [the separate owner demo](OWNER_DEMO_v0.7.11.md) after its real first owner registers. Keep the existing café account and setup state intact.

The other five accounts retain their ordinary roles. The cashier cannot use inventory management; kitchen screens withhold financial values; an Inventory Viewer can read inventory information but cannot change stock, approve a request or receive a delivery. The Owner and Lead Operator retain their normal differences in staff and owner administration.

Use separate browser profiles or independent browser sessions when testing roles side by side. Several private windows in the same browser can share one private session; signing out and back in is another way to switch accounts. On a shared tablet, sign out before handing it to the next tester.

## 3. Suggested account test sequence

| Account | Practical exercise | Check the role boundary |
| --- | --- | --- |
| `teacherowner` | Inspect employee access, approvals and settings; test owner invitations/removal after genuine first-owner setup | Owner actions may require current-password confirmation. If an older showcase requests first-owner setup, use the separate owner demo for its owner-administration exercise. |
| `teacherlead` | Open the business day, review operations, approve a stock request and close the day | Routine operations are available; owner/staff administration remains an owner responsibility. |
| `teachercashier` | Save and pay a sample order, add another order to its table and request a refill | Inventory and owner administration are unavailable. |
| `teacherkitchen` | Prepare a paid food ticket, serve the first wing batch and complete a refill | Preparation/service controls are available; financial values are withheld. |
| `teacherstock` | Search Sample stock, inspect expiry, record use/waste, submit a request and record a delivery | Inventory work is available; owner-only and financial workflows are unavailable. |
| `teacherviewer` | Inspect the same stock, batches, purchasing records and inventory report | Changes are unavailable and write requests are refused by the server. |

Follow the [teacher walkthrough](TEACHER_WALKTHROUGH_v0.7.11.md) for sample quantities and a full café exercise. The [user guide](USER_GUIDE_v0.7.11.md) explains the screens and prerequisites. An owner or lead opens the business day before the classroom payment exercise. Use fictional cash entries for that exercise; viewing the GCash QR does not verify a real payment.

Inventory remains café-wide. `teacherowner`, `teacherlead`, `teacherstock` and `teacherviewer` read the same stock according to permissions. The earlier automatic classroom sample preparation remains in place. Creating or changing a login does not create a separate stock balance or restore consumed samples.

Actions record the signed-in staff account. The shared login `teachercashier` distinguishes cashier actions from `teacherkitchen`, but it cannot distinguish two people who share `teachercashier`. Use separate personal accounts when testing attribution to individual people.

## 4. Test actual account creation and email recovery separately

These fixtures use addresses such as `teacherowner@example.test`. They are synthetic addresses, not real inboxes. Their initial approved state demonstrates operational roles; it is not proof that registration, owner invitations or email recovery delivered a message.

For genuine email tests:

1. Use a mailbox the tester can open.
2. Register through **Create employee account**, open the newest five-minute email link, choose a matching 6–15-character password and have an owner approve the role.
3. Test **Forgot your password?** on that personal account and follow its new email link.
4. To test an additional owner, use an installation whose genuine first-owner setup is complete, then have an owner use **Staff access → Owners → Invite owner** with a real recipient mailbox. If the older showcase asks for first-owner setup, use the separate owner demo after its first owner registers.
5. To test the first owner from the homepage, use [the separate first-owner demo](OWNER_DEMO_v0.7.11.md). Complete its real owner registration before preparing teacher accounts there.

Working SMTP settings and the mail worker are required for inbox delivery. Keep the shared teacher passwords unchanged during the operational walkthrough; use the new personal test account for password-change exercises so that the published role table remains usable for the next evaluator.

## 5. Preserve changes and handle a repeated setup

The table lists the initial credentials. The first successful setup stores which six staff IDs it created and returns `status: created`, with the six initial passwords. Repeating the command does not create duplicates, change passwords, restore roles, reactivate accounts or erase history.

On a repeat, the result is `status: existing`, or `status: disabled` if all six accounts are inactive. Each record shows the current username, role and status, plus `password_status: original` or `password_status: changed`. The repeat output does not print passwords. `original` means the published password still matches the stored password; an inactive account still cannot sign in. If it says `changed`, use the account's current password. The command does not recover that new password or reset it.

A name/email collision is refused before setup can take over an existing account. Keep the existing record and review the reported conflict; do not delete a person's account to force the example into place. A preparation error rolls back the attempted six-account creation.

Changes to a teacher account's displayed name, username or email do not turn it into an ordinary production account. Runtime checks identify the created staff IDs and refuse their access when development/demo configuration or the saved demo billing profile is no longer active.

## 6. Disable the published accounts after the evaluation

Run this from the same classroom host folder:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-teacher-accounts.sh --disable
```

This deactivates the six recorded teacher identities and revokes their access. It retains their staff IDs, transactions and audit history. The existing owner and other staff are preserved. Another usable owner outside this teacher-account set must remain so that the café retains administration.

Repeating the disable command is safe. Repeating the setup command afterward does not silently reactivate them. An authorized owner may separately manage their status through the normal Staff access workflow; teacher-account disabling is not an irreversible ban. Employee reactivation and owner-access restoration retain their usual role and ownership requirements. For a new exercise with all original credentials and roles, create a new isolated owner demo, complete its first-owner registration, and prepare the teacher accounts in that new demo.

## 7. Use the same six roles in a separate owner demo

After completing the owner demo's genuine first-owner registration and sign-in, run this from that demo's working copy:

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
sh setup-teacher-accounts.sh --owner-demo
```

For a named run, include that exact run name:

```sh
sh setup-teacher-accounts.sh --owner-demo --name lesson2
```

Use the selected demo's local address, not the deployed café URL, to access those accounts. For that same named run, disable its teacher accounts with:

```sh
sh setup-teacher-accounts.sh --owner-demo --name lesson2 --disable
```

The default and named demo databases are separate from the existing café. The same published usernames/passwords can exist independently in each deliberately prepared demo. Preparing the six role fixtures does not replace the real first-owner demonstration.

## Documentation and submission

The credential table is included directly in [README.md](../README.md) so the teacher does not have to search source files. It is also in this guide. These deliberately public fixture passwords may be committed with the release. Real owner passwords, SMTP credentials, private keys, `.env`, runtime storage and database backups stay out of GitHub. Use [Terminal Git instructions](GITHUB_UPLOAD_v0.7.11.md) for the source upload.

Use [verification](VERIFICATION_v0.7.11.md) for executed automated checks and their limits. Check the actual website, expected role and sample workflows after setup on the host; a prepared source ZIP does not itself create a live account.
