# EC-IPOMS v0.7.10

**Eclissi Café POS and operations management.** EC-IPOMS connects ordering and payment, table visits, unlimited-wing service, kitchen work, inventory, purchasing and staff reports.

Source repository: [an2nyCRL/EC-IPOMS](https://github.com/an2nyCRL/EC-IPOMS).

## Teacher: start here

1. Open the project's [classroom website](https://ec-ipoms-fresh-host.tail647e8c.ts.net/). This address is supplied by the project owner; the hosting Mac, Docker and internet connection must be running. The repository itself does not start the website.
2. Ask the existing Business Owner to invite your email through **Staff access → Owners → Invite owner** if you will evaluate administration. Open the newest email link within **five minutes**, choose your own account details and password, then sign in. [Full owner-account instructions](docs/OWNER_ACCOUNTS_v0.7.10.md).
3. To evaluate an employee role, choose **Create employee account** on the sign-in page, verify your email and choose a password. The Business Owner then reviews the application and approves its final role in **Staff access**. Use an individual account for each role being compared.
4. Open **Inventory → Stock**, click **Search items**, and type `Sample`. The classroom samples are shared café records and are prepared automatically in supported demo installations. An inventory-capable account can see them; they are not private to the owner who first loaded them.
5. Follow the test table below. The [teacher walkthrough](docs/TEACHER_WALKTHROUGH_v0.7.10.md) includes the first-owner demonstration and sample values; the [user guide](docs/USER_GUIDE_v0.7.10.md) explains normal operation screen by screen.

No passwords, invitation tokens or shared login credentials are published in this repository. An account already present in a particular classroom host is not a universal default account. New passwords must contain **6–15 characters**; common blocked passwords remain rejected. Account creation and password recovery use email links, with no SMS codes. The host needs working SMTP settings for real inbox delivery.

### What to test and what should happen

These are checks for the evaluator to perform, not claims that every live-device test has already passed. Use classroom transactions for the exercise; activity remains in that installation's history and reports.

| Area | Account to use | Exercise and expected result |
| --- | --- | --- |
| Sign-in and recovery | Any personal account | Submit blank fields, check consistent inline errors and the password eye button. Request a reset and use the latest five-minute email link. |
| Employee access | Business Owner plus a new employee | Register and verify an employee. Operational access starts only after owner approval; the requested role cannot grant ownership. |
| Additional owner | Existing Business Owner plus invited recipient | Invite a real mailbox, accept the link and sign in as the new owner. Another usable owner must remain before removing owner access. |
| First owner from the homepage | Fresh isolated owner demo | Follow [the separate demo guide](docs/OWNER_DEMO_v0.7.10.md). The selected email creates the first owner; public first-owner setup then closes. |
| Orders and cash payment | Cashier or Lead Operator | Open the business day as an owner/lead first. Save a sample order, review its total, record a classroom cash payment, and inspect change and the saved customer copy. |
| Table visits and add-on orders | Cashier or Lead Operator | Add another order to an occupied table. Both orders stay in the current visit; release becomes possible after the visit's work is settled. |
| Unli first serving | Cashier, then Kitchen Staff | Choose two distinct flavors per diner. Selecting a flavor adds three pieces. Register diner names, prepare the batch and confirm actual first-serving handoff; each selected diner's two-hour timer begins then. |
| Refills and kitchen scope | Kitchen Staff plus Cashier/Lead Operator | Request portions for eligible diners, then prepare and serve them. The request and kitchen actions have named staff; kitchen accounts do not receive financial values. |
| Inventory search and shared stock | Owner, Lead, Inventory Staff or Viewer | Type a multi-letter search without clicking back into the field. Compare the same sample item under another inventory-capable account; its stock belongs to the café. |
| Batches, purchasing and counts | Inventory Staff, with Owner/Lead review | Inspect expiry, use the earlier-expiring wings batch, approve the sample purchase request and complete the cups delivery. A physical count changes stock only after review. |
| Read-only inventory | Inventory Viewer | Browse stock, batches, purchasing and inventory reports. Stock changes and purchase approval are unavailable. |
| Reports and closing | Business Owner or Lead Operator | Generate the five report types for the test dates, compare record IDs and staff attribution, export a report, then review closing blockers and cash figures. |
| My account | Each personal account | Save optional contact and emergency-contact details; test password confirmation and matching 6–15-character new passwords. |

## Accounts and permissions

| Role | Main workspace and responsibilities |
| --- | --- |
| Business Owner | All café operations, staff/owner access, settings, reports and sensitive approvals |
| Lead Operator | Sales, payments, tables, kitchen, inventory, purchasing review, catalog, reports and closing |
| Cashier | Orders, payments, table visits, diner handoff, refill requests and customer copies |
| Kitchen Staff | Food preparation, initial wing servings, diner handoff and refills; financial values are withheld |
| Inventory Staff | Suppliers, stock/batch records, purchase requests, receiving, usage, waste, count observations and inventory reports |
| Inventory Viewer | Read stock, batches, purchasing and inventory reports; no inventory changes |

Employees self-register and verify their email, then await owner approval. An existing owner adds another owner by invitation. On a new unclaimed installation, the installer selects the first owner's email locally and that person completes the homepage registration. Several owners administer the **same café**; accounts do not create separate branch databases or separate stock balances.

Owner deactivation or conversion to an employee retains that person's historical identity and requires another active, verified usable owner to remain. [Owner account rules](docs/OWNER_ACCOUNTS_v0.7.10.md) explain the full process.

## A normal café workflow

1. **Open the business day:** an owner or lead opens **Reports & closing** and records the opening cash float.
2. **Take the order:** in **Point of sale**, select items and a table or takeaway service. Review quantities, choose first-serving Unli flavors where applicable, then use **Save order & review**.
3. **Record payment:** review the saved order and use **Proceed to payment**. Check the amount tendered and change for cash. For an actual GCash payment, staff verify receipt in the receiving account and record the reference; displaying the QR alone does not confirm payment.
4. **Serve the table:** the kitchen prepares paid work. For Unli customers, register one name or nickname per diner and confirm their first-serving handoff. Add orders to the current table and request permitted refills for eligible diners.
5. **Complete operations:** record stock use/waste and received deliveries, settle remaining work, release dining groups/table visits, review reports and close the business day.

The [user guide](docs/USER_GUIDE_v0.7.10.md) provides the buttons, prerequisites and expected outcomes for each step. Sales and refills do not automatically deduct invented ingredient recipes; stock usage is recorded explicitly.

## Classroom inventory is automatic

The supported development/demo setup prepares seven clearly labeled **Sample —** items, two fictional suppliers, dated batches and two purchasing examples. The existing-installation update prepares them automatically when a usable owner exists. In a newly installed demo, finish first-owner registration and sign in as that owner; sample preparation runs after successful sign-in. There is no required load command or username argument.

The samples are available to **all inventory-authorized accounts** in that installation. The username used by the older manual loader identified the action's recorder; it never restricted who could see the stock. Cashier and Kitchen Staff accounts retain their normal role scopes.

Previously loaded v0.7.9 samples are recognized. Updating, restarting or signing in again does not duplicate them, replenish used stock, move their expiry dates or undo classroom edits. Dates age normally from the original load date. Production or non-demo billing configurations do not receive fabricated stock. See [sample values and exercises](docs/TEACHER_WALKTHROUGH_v0.7.10.md#3-check-the-sample-records).

Automatic sample setup is identified in its setup/audit record; later stock actions record the actual staff member performing them. If preparation fails during owner sign-in, sign-in still succeeds and the owner sees a notice. Sign out and sign in as an owner again to retry. If the notice persists, ask the host maintainer to review the setup issue. Repeated successful sign-ins preserve existing samples.

## Installation, updates and Terminal upload

| Task | Guide |
| --- | --- |
| Update the existing Mac installation | [Data-preserving update to v0.7.10](UPDATING_v0.7.10.md) |
| Install on an empty host | [Fresh Docker setup](SETUP_DOCKER_TAILSCALE.md) |
| Demonstrate first-owner creation | [Separate first-owner demo](docs/OWNER_DEMO_v0.7.10.md) |
| Operate the system | [User guide](docs/USER_GUIDE_v0.7.10.md) |
| Evaluate accounts and workflows | [Teacher walkthrough](docs/TEACHER_WALKTHROUGH_v0.7.10.md) |
| Upload the complete project using Git commands | [Terminal GitHub upload](docs/GITHUB_UPLOAD_v0.7.10.md) |
| Review this release and executed checks | [Release notes](docs/RELEASE_v0.7.10.md) and [verification](docs/VERIFICATION_v0.7.10.md) |

The existing host directory can remain `~/Documents/EC-IPOMS-v0.6.3`. Keep its saved Docker project, database, private profiles and remote identity when updating. Use a separate clean source clone for GitHub; private configuration and database backups stay with the host. The Git guide uses `git clone`, `git add`, `git commit` and `git push` from Terminal.

GitHub holds the source. The PHP/MySQL application runs on its configured host; GitHub Pages cannot run it. An upload does not deploy an update to the classroom Mac. If the repository is private, provide the teacher access before submission.

## Course documents and scope

The [course SDD](docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx) retains the supplied format and corrected clickable Table of Contents. [Current behavior changes](docs/SDD_CHANGE_NOTE_v0.7.10.md) are documented separately; the older document has not been relabeled as a fully rewritten SDD. The separate RTM remains the recovered course document. Confirm the course-specific meaning/template of “RDM” using [submission status](docs/SUBMISSION_STATUS_v0.7.6.md).

The supplied payment QR, historical staff identities and migration history are retained. Receipt/customer-copy configuration is not a claim of tax registration approval. Attendance and isolated multi-branch tenancy are outside the current scope. Earlier versioned QA files remain historical; use the current verification guide for this release's checks and their limits.
