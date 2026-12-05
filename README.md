# EC-IPOMS v0.7.11

**Eclissi Café POS and operations management.** EC-IPOMS connects ordering and payment, table visits, unlimited-wing service, kitchen work, inventory, purchasing and staff reports.

Source repository: [an2nyCRL/EC-IPOMS](https://github.com/an2nyCRL/EC-IPOMS).

## Teacher: start here

Open the [classroom website](https://ec-ipoms-fresh-host.tail647e8c.ts.net/). The hosting Mac, Docker and internet connection must be running. The repository itself does not start the website.

**Host preparation is required once:** apply v0.7.11, start the existing classroom system, then run the following from its existing folder:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-teacher-accounts.sh
```

This creates the six dedicated accounts below. Downloading the ZIP, uploading the repository or applying the ordinary update alone does not create them. The setup requires a usable owner already present and supported development/demo billing. It preserves the existing `demoowner`, other staff, their passwords and business records. See [teacher account setup and logins](docs/TEACHER_ACCOUNTS_v0.7.11.md).

### Ready-made teacher logins

| Account type | Username | Initial password | Start with |
| --- | --- | --- | --- |
| Business Owner | `teacherowner` | `OwnerDemo26!` | Staff access, settings, reports and approvals; owner management after completed first-owner setup |
| Lead Operator | `teacherlead` | `LeadDemo26!` | Open the day, sales, tables, kitchen, inventory and closing |
| Cashier | `teachercashier` | `CashDemo26!` | Orders, payments, table visits and refill requests |
| Kitchen Staff | `teacherkitchen` | `KitchenDemo26!` | Preparation, first-serving handoff and refills |
| Inventory Staff | `teacherstock` | `StockDemo26!` | Suppliers, stock, batches, purchasing, counts and inventory reports |
| Inventory Viewer | `teacherviewer` | `ViewDemo26!` | Read stock, batches, purchasing and inventory reports |

These are intentionally published **classroom-only** credentials. Use **Username + Password** on the normal sign-in page; no terminal PIN or email link is needed to sign in with these preapproved synthetic accounts. Passwords are case-sensitive. The dedicated owner account has full owner authority over the selected demo café. Its password is separate from the existing owner's private password.

After setup, sign in with the role being evaluated. Use separate browser profiles or separate browser sessions when comparing roles, or sign out before changing accounts. Open **Inventory → Stock** with `teacherowner`, `teacherlead`, `teacherstock` or `teacherviewer` and search `Sample`; all four see the same café inventory according to their permissions.

Older showcases that still use the original `demoowner` may not have completed genuine first-owner registration. The prepared role logins still support operational evaluation, but **Staff access → Owners** can require first-owner setup before invitations or owner removal. If that message appears, demonstrate those owner-administration exercises in [the separate owner demo](docs/OWNER_DEMO_v0.7.11.md) after its real first owner registers. Keep the existing café account and setup state intact.

The table contains the **initial** passwords. Repeating setup preserves later password changes, role changes and deactivations. It does not reset or reactivate an account. Keep these shared role logins available for the operational demonstration; use separate personal accounts for password-change and email-recovery exercises.

### Test genuine registration and email recovery

The teacher accounts use synthetic `@example.test` addresses. They cannot receive real registration, invitation or reset email. To test those workflows, register an additional account with a real mailbox through **Create employee account**, or, after genuine first-owner setup is complete, have an owner send a real owner invitation through **Staff access → Owners → Invite owner**. The recipient opens the newest five-minute link and chooses their own password. Employee access then requires owner approval. [Owner-account instructions](docs/OWNER_ACCOUNTS_v0.7.11.md) explain both flows.

New passwords must contain **6–15 characters**; common blocked passwords remain rejected. Registration and password recovery use email links, with no SMS codes. The host needs working SMTP settings for real inbox delivery.

The [teacher walkthrough](docs/TEACHER_WALKTHROUGH_v0.7.11.md) explains first-owner registration and sample exercises. The [user guide](docs/USER_GUIDE_v0.7.11.md) explains normal operation screen by screen. Actions identify the signed-in account; several people sharing one published login are recorded under that same identity. Use individual accounts when evaluating attribution to different people.

### What to test and what should happen

These are checks for the evaluator to perform, not claims that every live-device test has already passed. Use classroom transactions for the exercise; activity remains in that installation's history and reports.

| Area | Account to use | Exercise and expected result |
| --- | --- | --- |
| Sign-in and recovery | Any demo login for field checks; a real-mailbox account for reset | Submit blank fields, check consistent inline errors and the password eye button. Request a reset and use the latest five-minute email link. |
| Employee access | `teacherowner` plus a new real-mailbox employee | Register and verify an employee. Operational access starts only after owner approval; the requested role cannot grant ownership. |
| Additional owner | Owner on an installation with completed first-owner setup, plus a real-mailbox recipient | Invite a real mailbox, accept the link and sign in as the new owner. Another usable owner must remain before removing owner access. Use the separate owner demo if the older showcase requests first-owner setup. |
| First owner from the homepage | Fresh isolated owner demo | Follow [the separate demo guide](docs/OWNER_DEMO_v0.7.11.md). The selected email creates the first owner; public first-owner setup then closes. |
| Orders and cash payment | `teachercashier` or `teacherlead` | Open the business day as an owner/lead first. Save a sample order, review its total, record a classroom cash payment, and inspect change and the saved customer copy. |
| Table visits and add-on orders | `teachercashier` or `teacherlead` | Add another order to an occupied table. Both orders stay in the current visit; release becomes possible after the visit's work is settled. |
| Unli first serving | `teachercashier`, then `teacherkitchen` | Choose two distinct flavors per diner. Selecting a flavor adds three pieces. Register diner names, prepare the batch and confirm actual first-serving handoff; each selected diner's two-hour timer begins then. |
| Refills and kitchen scope | `teacherkitchen` plus `teachercashier` or `teacherlead` | Request portions for eligible diners, then prepare and serve them. The request and kitchen actions have named staff; kitchen accounts do not receive financial values. |
| Inventory search and shared stock | `teacherowner`, `teacherlead`, `teacherstock` or `teacherviewer` | Type a multi-letter search without clicking back into the field. Compare the same sample item under another inventory-capable account; its stock belongs to the café. |
| Batches, purchasing and counts | `teacherstock`, with `teacherowner` or `teacherlead` review | Inspect expiry, use the earlier-expiring wings batch, approve the sample purchase request and complete the cups delivery. A physical count changes stock only after review. |
| Read-only inventory | `teacherviewer` | Browse stock, batches, purchasing and inventory reports. Stock changes and purchase approval are unavailable. |
| Reports and closing | `teacherowner` or `teacherlead` | Generate the five report types for the test dates, compare record IDs and staff attribution, export a report, then review closing blockers and cash figures. |
| My account | Each role for profile checks; a personal account for password changes | Save optional contact and emergency-contact details; test password confirmation and matching 6–15-character new passwords. |

## Accounts and permissions

| Role | Main workspace and responsibilities |
| --- | --- |
| Business Owner | All café operations, staff/owner access, settings, reports and sensitive approvals |
| Lead Operator | Sales, payments, tables, kitchen, inventory, purchasing review, catalog, reports and closing |
| Cashier | Orders, payments, table visits, diner handoff, refill requests and customer copies |
| Kitchen Staff | Food preparation, initial wing servings, diner handoff and refills; financial values are withheld |
| Inventory Staff | Suppliers, stock/batch records, purchase requests, receiving, usage, waste, count observations and inventory reports |
| Inventory Viewer | Read stock, batches, purchasing and inventory reports; no inventory changes |

For ordinary accounts, employees self-register and verify their email, then await owner approval. The six explicitly prepared teacher fixtures are already approved so that role testing can start immediately. After genuine first-owner setup is complete, an existing owner adds another owner by invitation. On a new unclaimed installation, the installer selects the first owner's email locally and that person completes the homepage registration. Several owners administer the **same café**; accounts do not create separate branch databases or separate stock balances.

Owner deactivation or conversion to an employee retains that person's historical identity and requires another active, verified usable owner to remain. [Owner account rules](docs/OWNER_ACCOUNTS_v0.7.11.md) explain the full process.

## Finish the teacher-account demonstration

From the same host folder, run this to deactivate only the six prepared teacher accounts and revoke their access:

```sh
sh setup-teacher-accounts.sh --disable
```

Another usable owner outside this six-account set must remain. Accounts and their history are retained; the original owner and other staff are preserved. Repeating setup does not undo this disable action. An authorized owner can separately manage account status through the normal Staff access rules. The public teacher identities are also refused when the installation is outside development/demo configuration or its saved billing profile is no longer demo. [The teacher account guide](docs/TEACHER_ACCOUNTS_v0.7.11.md) explains preservation, changed credentials and the separate-demo option.

## A normal café workflow

1. **Open the business day:** an owner or lead opens **Reports & closing** and records the opening cash float.
2. **Take the order:** in **Point of sale**, select items and a table or takeaway service. Review quantities, choose first-serving Unli flavors where applicable, then use **Save order & review**.
3. **Record payment:** review the saved order and use **Proceed to payment**. Check the amount tendered and change for cash. For an actual GCash payment, staff verify receipt in the receiving account and record the reference; displaying the QR alone does not confirm payment.
4. **Serve the table:** the kitchen prepares paid work. For Unli customers, register one name or nickname per diner and confirm their first-serving handoff. Add orders to the current table and request permitted refills for eligible diners.
5. **Complete operations:** record stock use/waste and received deliveries, settle remaining work, release dining groups/table visits, review reports and close the business day.

The [user guide](docs/USER_GUIDE_v0.7.11.md) provides the buttons, prerequisites and expected outcomes for each step. Sales and refills do not automatically deduct invented ingredient recipes; stock usage is recorded explicitly.

## Classroom inventory is automatic

The supported development/demo setup prepares seven clearly labeled **Sample —** items, two fictional suppliers, dated batches and two purchasing examples. The existing-installation update prepares them automatically when a usable owner exists. In a newly installed demo, finish first-owner registration and sign in as that owner; sample preparation runs after successful sign-in. There is no required load command or username argument.

The samples are available to **all inventory-authorized accounts** in that installation. The username used by the older manual loader identified the action's recorder; it never restricted who could see the stock. Cashier and Kitchen Staff accounts retain their normal role scopes.

Previously loaded v0.7.9 samples are recognized. Updating, restarting or signing in again does not duplicate them, replenish used stock, move their expiry dates or undo classroom edits. Dates age normally from the original load date. Production or non-demo billing configurations do not receive fabricated stock. See [sample values and exercises](docs/TEACHER_WALKTHROUGH_v0.7.11.md#3-check-the-sample-records).

Automatic sample setup is identified in its setup/audit record; later stock actions record the actual staff member performing them. If preparation fails during owner sign-in, sign-in still succeeds and the owner sees a notice. Sign out and sign in as an owner again to retry. If the notice persists, ask the host maintainer to review the setup issue. Repeated successful sign-ins preserve existing samples.

## Installation, updates and Terminal upload

| Task | Guide |
| --- | --- |
| Update the existing Mac installation | [Data-preserving update to v0.7.11](UPDATING_v0.7.11.md) |
| Install on an empty host | [Fresh Docker setup](SETUP_DOCKER_TAILSCALE.md) |
| Demonstrate first-owner creation | [Separate first-owner demo](docs/OWNER_DEMO_v0.7.11.md) |
| Operate the system | [User guide](docs/USER_GUIDE_v0.7.11.md) |
| Prepare all six teacher logins | [Teacher accounts and passwords](docs/TEACHER_ACCOUNTS_v0.7.11.md) |
| Evaluate accounts and workflows | [Teacher walkthrough](docs/TEACHER_WALKTHROUGH_v0.7.11.md) |
| Upload the complete project and updated SDD using Git commands | [Terminal GitHub upload](docs/GITHUB_UPDATE_WITH_SDD_v0.7.11.md) |
| Review this release and executed checks | [Release notes](docs/RELEASE_v0.7.11.md) and [verification](docs/VERIFICATION_v0.7.11.md) |

The existing host directory can remain `~/Documents/EC-IPOMS-v0.6.3`. Keep its saved Docker project, database, private profiles and remote identity when updating. Use a separate clean source clone for GitHub; private configuration and database backups stay with the host. The Git guide uses `git clone`, `git add`, `git commit` and `git push` from Terminal.

GitHub holds the source. The PHP/MySQL application runs on its configured host; GitHub Pages cannot run it. An upload does not deploy an update to the classroom Mac. If the repository is private, provide the teacher access before submission.

The [owner-demo filename fix](docs/OWNER_DEMO_FILENAME_FIX_v0.7.11.md) gives the command-line helper the distinct name `profile-cli.php`, preventing collisions with `Profile.php` on case-insensitive Macs. Existing owner-demo images remain supported, and applying this source patch preserves owner accounts, private profiles and database volumes.

## Course documents and scope

The full [current course SDD](docs/academic/EC-IPOMS_SDD_v0.7.11_Revised.docx) is updated for v0.7.11 and retains the supplied template and clickable Table of Contents. It documents the 6–15-character new-password rule, automatic demo inventory, stock-search behavior, all six teacher-account roles, and the distinction between classroom accounts, employee registration and genuine first-owner setup. Its data dictionary, requirements traceability, recorded verification results and revision history are also updated.

The [previous SDD](docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx) and [original release change note](docs/SDD_CHANGE_NOTE_v0.7.11.md) remain as historical release references. The separate RTM remains the recovered course document. Confirm the course-specific meaning/template of “RDM” using [submission status](docs/SUBMISSION_STATUS_v0.7.6.md).

The original [RELEASE.json](RELEASE.json) and [QA evidence](docs/VERIFICATION_v0.7.11.md) describe the original runtime release. [GITHUB_PUBLICATION.json](GITHUB_PUBLICATION.json) records the revised SDD and the [owner-demo filename fix](docs/OWNER_DEMO_FILENAME_FIX_v0.7.11.md). The application version remains v0.7.11.

The supplied payment QR, historical staff identities and migration history are retained. Receipt/customer-copy configuration is not a claim of tax registration approval. Attendance and isolated multi-branch tenancy are outside the current scope. Earlier versioned QA files remain historical; use the current verification guide for this release's checks and their limits.
