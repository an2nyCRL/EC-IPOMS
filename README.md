# EC-IPOMS v0.7.6

Source repository: [an2nyCRL/EC-IPOMS](https://github.com/an2nyCRL/EC-IPOMS).

Eclissi Café POS and operations management. This release uses **email links for registration and password recovery**. SMS has been removed from the active application, interface and deployment. No SMS provider account, API key, credits, mobile verification or recovery code is required.

## Start here

| Task | Guide |
| --- | --- |
| Update the existing café installation | [UPDATING_v0.7.6.md](UPDATING_v0.7.6.md) |
| Install on an empty host | [SETUP_DOCKER_TAILSCALE.md](SETUP_DOCKER_TAILSCALE.md) |
| Create/manage owner accounts | [Owner accounts](docs/OWNER_ACCOUNTS_v0.7.3.md) |
| Prepare the teacher's access and test the system | [Teacher testing](docs/TEACHER_TESTING_v0.7.6.md) |
| Check the four submission items | [Submission status](docs/SUBMISSION_STATUS_v0.7.6.md) |
| Review executed checks and limitations | [Verification](docs/VERIFICATION_v0.7.6.md) |

The existing host folder can remain `~/Documents/EC-IPOMS-v0.6.3`. Keep Docker project `ec-ipoms-fresh-063` and its saved database, private profiles and remote identity when updating. The original folder name does not determine the version of its contents.

## Accounts and permissions

On an unclaimed installation, the locally selected owner's email can complete **Set up Business Owner account** from the homepage. That person follows the five-minute email link and chooses their own password. The first-owner route closes after successful setup.

An existing owner adds another through **Staff access → Owners → Invite owner**. Each recipient accepts the email invitation and uses an individual account. Several owners can administer the same café. Public employee signup does not grant owner access.

Employees self-register, follow their email link and set a password. An owner reviews the requested role before operational access is enabled. Password reset also uses an email link. Optional phone and emergency-contact details are ordinary profile information.

| Role | Main responsibilities |
| --- | --- |
| Business Owner | All operations, staff access, settings, financial reports and sensitive approvals |
| Lead Operator | Sales, table service, kitchen, inventory, purchasing review, operational reports and closing |
| Cashier | Orders, payments, table visits, diner handoff, refill requests and customer copies |
| Kitchen Staff | Preparation, initial wing batches, diner handoff and refills; financial values are withheld |
| Inventory Staff | Suppliers, stock/batch records, purchase requests, receiving, usage, waste and count observations |
| Inventory Viewer | Read inventory, batches, purchasing and stock reports |

Owners can change another owner to an employee or deactivate the account while another usable active owner remains. Sessions are revoked and historical staff attribution is retained. No owner identity is physically deleted. All current owners are trusted administrators of one café; separate business/branch data isolation is not implemented.

## Café workflows

- Order and pay first. Regular orders and Unli orders share table visits; add-on orders do not restart an existing diner's two-hour timer.
- First wing serving: select two distinct flavors per diner. Each flavor selection adds three pieces automatically. Refills use three-piece portions with at most two portions per selected eligible diner.
- Kitchen staff receive preparation and refill work in their own workspace. Cashiers and kitchen staff use individual accounts for attribution.
- The supplied receiving QR appears at checkout unless an owner-saved replacement or removal takes precedence. Staff verify receipt in the receiving account; displaying the QR does not automatically confirm payment.
- Inventory supports raw materials, expiry batches, earliest-expiry usage, suppliers, purchase approval, partial receiving, counts, waste and reorder suggestions. Ingredient use is explicitly recorded; sales do not deduct invented recipes.
- Reports cover sales, transactions, stock, dining/kitchen service and staff activity, with CSV and print/save-PDF output. Access is role-scoped.
- The café is recorded as non-VAT based on the owner's information. Customer copies remain placeholders pending applicable business registration acceptance; no registration approval is invented.
- Attendance is outside this system's scope.

The v0.7.4 visual design is retained, including uniform inline errors, password reveal controls, responsive workspaces and the three-piece flavor picker. Password creation remains 15–64 characters for password-only sign-in.

## Deployment and submission

GitHub hosts the source code. The running POS requires its own PHP/PDO and MySQL deployment; the repository URL is not the application URL. The supplied Docker setup can expose the saved application through Tailscale Funnel. The actual address comes from the configured host; no example hostname in this repository is a working deployment claim. The host, Docker, tunnel and internet connection must remain available during evaluation.

Use a separate evaluation installation for test sales, cancellations, waste and closing exercises. Let the teacher create a personal owner account or accept an owner invitation before submission. An expiring invitation link is not the deployed application URL. Keep passwords, API keys, database dumps, `.env` and `storage` out of GitHub and submission documents.

The latest recovered academic SDD and RTM are v0.6.2 documents. They need alignment with the v0.7.x features before final submission; this source release does not silently relabel them as current. The user's term “RDM” still needs its course-specific meaning confirmed. See the submission-status document.

Migration `014_sms_verification` remains immutable solely so databases that applied v0.7.5 can upgrade safely. Retained compatibility files and historical tests do not enable SMS. The updater stops an old SMS worker and prevents its automatic restart without deleting private files or historical records.

No live café database, default owner password, SMTP credential or verified deployment URL is included. The supplied payment QR remains unchanged. Earlier versioned QA documents are historical; use the current verification guide for fresh evidence.
