# EC-IPOMS v0.7.6 — Teacher testing guide

This guide covers evaluator access and representative café workflows. **The manual checks below are to be executed; they are not recorded as passed.** Record the environment, date, account role, result and relevant record IDs during evaluation.

## 1. Prepare the evaluation and account handoff

Use a separate evaluation deployment for fabricated orders, simulated payments, inventory changes, cancellations, account deactivation and day closing. Do not add test transactions to the café’s live business records. Confirm the evaluation address and database before starting. Several owners in one installation share the same café records; separate accounts do not create branch or tenant isolation.

Confirm that email delivery works, the application opens at its stable sign-in address, and the evaluation catalog has usable stock and the required recipe/portion settings. A queued email does not establish that it reached the inbox.

Choose the appropriate owner route:

- **Existing installation:** an active Business Owner opens **Staff access → Owners**, invites the teacher’s email, records a reason and confirms their password when requested. The teacher opens the latest invitation within **five minutes**. A new recipient enters their name, username, password and confirmation, then acknowledges full owner access. An existing active, verified employee accepts with their current password and keeps that identity.
- **First-owner demonstration:** use the separate [owner demo](OWNER_DEMO_v0.7.3.md), with its own database and local address. The installer configures the intended owner’s email. The homepage first-owner form sends that mailbox a five-minute link for choosing a password. Completing setup seals public first-owner creation. Never reset an existing installation merely to demonstrate this screen.

**Have the teacher accept the invitation, choose their own password where applicable, and successfully sign in before submitting the project.** If the link expires, an owner issues a replacement. Submit the application’s stable entry address, not an invitation or account-link URL. Include the actual access instructions for that environment; this guide does not supply a deployed URL.

Do not put passwords, mail credentials, keys or invitation tokens in the README or submission. v0.7.6 uses email links for account creation and password recovery; SMS setup is not required. See [owner account rules](OWNER_ACCOUNTS_v0.7.3.md) and the active [account screens](../public/assets/auth-v064.js).

## 2. Check each role with an individual account

Employees self-register, verify their email and await owner approval of their final role. Use separate sign-ins so attribution can be checked.

| Role | Main evaluation scope |
| --- | --- |
| Business Owner | Staff and owner access, settings, café operations and reports |
| Lead Operator | Orders, kitchen service, inventory, reports and daily closing |
| Cashier | Orders, payments, dining tables and service handoff |
| Kitchen Staff | Food preparation, Unli servings, refills and handoff |
| Inventory Staff | Receiving, stock use/counts and purchase requests |
| Inventory Viewer | Stock, batches, purchase history and inventory reports; no stock changes |

Confirm that unavailable actions remain inaccessible after navigating or refreshing. Employee role selection must not grant owner access. Owner invitations are a separate controlled workflow. These scopes follow the [account role descriptions](../public/assets/auth-v064.js).

## 3. Manual workflow checklist — to be executed

- [ ] **Login, registration and recovery:** submit empty username/password fields individually and together; check consistent inline errors and focus. Register an employee, follow the email link, confirm matching passwords and owner approval. Request a password reset, use its latest five-minute link and sign in again. Check password reveal controls. No screen should request an SMS code or mandatory recovery mobile number.

- [ ] **POS and cash:** open the evaluation business day with an appropriate opening float. Add menu items, inspect descriptions/sizes, change quantities and review totals before payment. Record a simulated cash sale in the evaluation copy; check amount tendered, change, receipt and receiving cashier. Repeated clicking must not create duplicate payment records.

- [ ] **GCash QR:** choose GCash, display/enlarge the QR and check the receiving name and amount instructions. Scanning a static QR does not automatically confirm settlement. In actual operation, staff verify receipt in the receiving account and record the payment reference before confirming payment. Use evaluation records for simulated confirmation; a QR preview is not proof of a bank transfer. See [payment QR behavior](../public/assets/payment-qr-v064.js).

- [ ] **Regular tables and added orders:** start an order at a table, complete it, then choose **Add order** on the occupied table. Confirm both orders remain linked to the current visit. Attempt **Release table** with unfinished work, then settle/cancel outstanding orders, complete service and release the table when ready. Check the table returns to available. See [table service](../app/Modules/TableService.php).

- [ ] **Unli first serving:** choose flavors before paying. One tap adds **three pieces** of a flavor; another removes it. Each diner’s first serving requires **two distinct flavors**, three pieces each: six pieces per diner. For a group, choose the number of diners receiving each shared flavor; do not click once per piece. Confirm incomplete or invalid allocations cannot proceed. See [portion rules](../app/Modules/UnliPortions.php) and the [flavor picker](../public/assets/flavor-picker-v072.js).

- [ ] **Kitchen and refills:** use the Kitchen Staff account to locate the paid order, advance preparation and confirm handoff. Check the first serving and diner timers. Request refills for eligible diners using three-piece flavor portions, up to two portions per selected diner; a refill need not contain six pieces. Verify requested, prepared and served states and the responsible staff. Resolve holds before continuing. See [session service](../app/Modules/Sessions.php).

- [ ] **Inventory and purchasing:** inspect item units, stock and batch balances. Create a supplier purchase draft, submit it, have an owner or another Lead Operator review it, mark it ordered and receive the actual evaluation quantities. Try a partial receipt and inspect the remainder. Record batch codes and expiry dates, or explicitly choose no expiry where permitted. Expired receipts and normal use of expired/unverified stock should be rejected. Check waste/count records and reviewer attribution. See [purchasing](../app/Modules/InventoryPurchasing.php) and [batch rules](../app/Modules/InventoryLots.php).

- [ ] **Reports and closing:** generate Sales summary, Transactions and exceptions, Stock movement and counts, Dining and kitchen service, and Staff activity for the evaluation period. Compare figures and exported details with recorded orders, payments, batches and refills; distinguish order creator from payment receiver and later action executor. Review closing blockers, refresh changed figures, count cash and follow the explanation/approval flow for a variance. Confirm a closed day retains its saved figures. See [report definitions](../public/assets/reports-v064.js) and [closing rules](../app/Modules/Reports.php).

- [ ] **My account:** update optional contact and emergency-contact name, relationship and number. Check validation, saving and password reveal. These contacts remain separate from account authentication.

## 4. Record the outcome

Mark each check passed, failed, blocked or not run. For a failure, record the role, steps, expected result, observed message and record ID; attach a screenshot without credentials or private contact details. Record actual inbox delivery and target-device behavior separately from source or automated-test evidence. Leave unexecuted checks unmarked rather than implying they passed.
