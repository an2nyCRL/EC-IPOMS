# EC-IPOMS user guide — v0.7.11

This guide explains the everyday screens and the roles allowed to use them. For an evaluation checklist and the supplied fictional records, see [Teacher walkthrough](TEACHER_WALKTHROUGH_v0.7.11.md). For installation and updates, use [the project README](../README.md).

## 1. Choose your evaluation account and sign in

For the six ready-made classroom roles, use the username/password table in [Teacher accounts](TEACHER_ACCOUNTS_v0.7.11.md) or the repository README. The host first applies this release and runs `sh setup-teacher-accounts.sh`. The table does not become active merely by downloading or uploading the project. These are separate accounts from the existing `demoowner`; its password is preserved.

The teacher logins are preapproved synthetic fixtures with no deliverable email inbox. Use normal password sign-in, with no terminal PIN. Use separately registered real-mailbox accounts for registration, password change, owner invitation and email-reset exercises. Shared role logins record their account identity, so personal accounts are needed to distinguish several individual testers.

Open the application address supplied by the project owner. Enter your **Username** and **Password**, then select **Sign in**. The eye button reveals or hides a password while you check it. Blank fields and invalid values are explained beside the relevant field.

The classroom address is [the configured EC-IPOMS site](https://ec-ipoms-fresh-host.tail647e8c.ts.net/). Its hosting Mac, Docker and network must be running. This guide does not claim that the host is currently online.

### Register an employee

1. On the sign-in page, choose **Create employee account**.
2. Enter your full name, username, email and requested role. A username has 3–50 characters, starts with a letter and uses letters, numbers, dots, underscores or hyphens.
3. Select **Send verification link**. Open the latest email link and complete the password form within five minutes of issuance.
4. Choose and confirm a **6–15-character password**. Common blocked passwords may still be refused.
5. Ask the Business Owner to review your application in **Staff access** and approve the appropriate role. Verification and a role request do not grant operational access on their own.
6. Sign in once the account is approved. The navigation reflects your final role.

### Create or manage owners

After genuine first-owner setup is complete, an existing owner opens **Staff access → Owners → Invite owner** and sends an invitation to the intended person's real email. The recipient accepts the latest five-minute link. First-owner creation from the homepage is available only on an unclaimed installation with the intended mailbox configured locally. Follow [Owner accounts](OWNER_ACCOUNTS_v0.7.11.md) for both cases and the last-owner safeguard. If an older `demoowner` showcase requests first-owner setup before owner invitations/removal, demonstrate those steps in the separate owner demo after its real first owner registers. Its prepared role logins remain available for ordinary operational evaluation.

### Reset a forgotten password

Choose **Forgot your password?**, enter your username or verified email and select **Send reset link**. Open the latest link within five minutes, choose matching new passwords and sign in again. An expired or replaced link requires a new request. Email delivery needs working SMTP settings on the host; an accepted request alone does not establish inbox delivery. SMS verification is not part of this workflow.

## 2. Understand the role workspaces

| Role | Main tasks |
| --- | --- |
| Business Owner | All café workflows, settings, staff/owner access and sensitive approvals |
| Lead Operator | Sales, tables, kitchen, inventory, catalog, operational reports and closing |
| Cashier | Orders, payments, table visits, Unli diner handoff/refill requests and customer copies |
| Kitchen Staff | Paid preparation work, initial wing batches, diner handoff and refills |
| Inventory Staff | Suppliers, receiving, batches, stock use/waste, count observations, purchase requests and inventory reports |
| Inventory Viewer | Read stock, batches, purchasing and inventory reports |

Accounts share the café's operational records. Role permissions determine which screens and actions are available. The system records the signed-in staff identity; use separate accounts when comparing cashier, kitchen and inventory work. Several people sharing one teacher login appear under that same account.

## 3. Open the business day

An owner or Lead Operator opens **Reports & closing**. Choose **Open today’s business day**, enter the actual opening cash float and confirm. The café date uses Manila time. Opening float is the starting drawer amount, not sales revenue.

For a classroom exercise, agree on a fictional opening float and use only the evaluation installation's transactions. Keep the same figures for the closing exercise.

## 4. Create and pay an order

1. Open **Point of sale** or the **New order** shortcut.
2. Choose food, drinks or an Unli package. Inspect the description, size and price; adjust quantities in **Current order**.
3. Choose a table for dine-in service or the appropriate takeaway option. Enter any supported kitchen note.
4. For an Unli order, choose the first-serving flavors before saving. The first serving is **two distinct flavors per diner, three pieces per flavor**. A selected flavor represents a three-piece portion. For several diners, use the group allocation controls instead of clicking once per piece.
5. Select **Save order & review**. Review the saved items, quantities and total.
6. Select **Proceed to payment**, choose the method and enter the required payment details.
7. Confirm once. Check the saved payment and customer copy in the resulting screen or **Order history**.

For cash, the tender must cover the amount due and the application shows change. For an actual GCash payment, show the supplied receiving QR, verify the recipient and receipt of funds in the receiving account, then record the reference. The QR image does not automatically verify settlement. In a classroom cash exercise, the recorded amount is a simulation in the evaluation database; no real transfer is required to test the cash workflow.

If the application says a payment is already recorded but a related view could not refresh, reopen the saved record or retry the read. A failed customer-copy download does not mean the payment should be collected again. If an order save outcome is uncertain, use its **Check / retry order** action so the same request is checked.

## 5. Keep orders in the same table visit

Open **Tables & dining** to see current visits. Choose **Add order** for an occupied table, or **Add order to table** from an Unli group, to add food or drinks to the current visit. The add-on order has its own saved order/payment record and remains connected to that table visit.

Adding an order does not restart an existing diner's two-hour timer. A table can contain the records for several orders or Unli groups. Release a table only after its pending orders, dining groups, charges and service work are resolved. If release is refused, follow the listed blocker and retry after resolving it.

## 6. Prepare and serve Unli wings

After payment, register one name or nickname for every paid diner. No legal ID is required for the timer. **Kitchen queue** shows the initial serving for preparation. Advance the batch through the available preparation states until it is ready.

When the selected diners actually receive their first serving, use **Serve selected diners** or the relevant handoff action. Select the diners receiving their food, confirm the handoff and use **Confirm handoff & start timers**. Each selected diner receives a fixed two-hour deadline. Diners served later keep their own start times.

To request a refill, open the group and choose **Choose diners & refill**. Select eligible active diners, then choose the permitted item or wing flavors. Wings use three-piece portions, with at most two portions per selected eligible diner. A refill may contain fewer than six pieces; the maximum is not a requirement to order both portions. Package inclusions determine access to other refill types.

Kitchen staff update the request through preparation and service. Check **Refill history** for requested and served details. A service hold, an ended timer or an ineligible package can block a request; address the displayed condition instead of creating another account or group to bypass it.

When a diner finishes, use **End dining** for that diner, or the authorized group action when the whole group has finished. Record any applicable leftovers and settle the resulting work before releasing the group and table.

## 7. Work with inventory

### Stock and search

Open **Inventory → Stock**. **Search items** filters names and units as you type. The search remains active while results change, so a multi-letter query can be entered continuously. Use **Clear search** to return to the unfiltered list.

For classroom data, search `Sample`. Supported demo updates prepare the sample records automatically when an owner exists; a fresh demo prepares them after the first owner signs in. There is no required load command or owner username. Other inventory-authorized accounts see the same stock, and changing users does not create a separate balance.

Previously loaded samples retain their actual current state. Used or wasted stock is not replenished automatically, received purchase orders stay received, and expiry dates age from the original preparation date. Ordinary café item definitions remain separate from the labeled samples.

Automatic sample setup is identified in its setup/audit record; later stock actions record the actual staff member performing them. If the owner sees a notice that sample preparation failed, the sign-in still succeeded. Sign out/sign in as an owner to retry. If the notice persists, ask the host maintainer to review the setup issue. The samples are for development/demo installations; production or real-billing configurations are excluded.

### Receive stock and record expiry

Use **Receive stock** when recording a delivery that is not being received against an existing purchase order. Select the item, quantity in its counting unit, supplier/date and any available unit cost/reference. Enter the batch label and expiry information required for that item. Nonperishable items such as the sample cups have a no-expiry policy. A newly received batch that is already expired is rejected.

In **Batches & expiry**, inspect the physical balance, usable quantity and batch dates. Expired or unresolved expiry stock is not available for ordinary preparation use. Keep stock units consistent: grams, millilitres and pieces have different meanings, and the unit label belongs with every quantity.

### Record use, waste or a physical count

Use **Record use or waste** for actual consumption or disposal. Enter the quantity and reason. Ordinary use consumes eligible stock with the earliest expiry first. Use **Record waste** for expired or damaged stock; it remains visible in history with its reason and recorder.

Use **Count stock** for the quantity physically observed. A saved count is an observation and does not immediately change stock. An authorized owner/lead reviews the count; applying the review records the exact correction. A Lead Operator cannot approve their own count. Include expired stock in a physical count even when it is unusable.

### Purchase from a supplier

In **Suppliers**, create or review supplier details. In **Purchasing**, prepare a request with its supplier, expected date, items, quantities and unit costs, then submit it for review.

An owner or a different Lead Operator can review the request; an owner is allowed to review their own classroom request. Approval makes the outstanding quantities visible as incoming stock. Mark the order placed through the purchasing workflow before receiving its delivery. These status changes record the workflow; they do not send an order or payment to a supplier.

Choose **Receive delivery** on the purchase order and enter only the quantities that arrived. Partial deliveries leave the remainder outstanding. Over-receiving is rejected. A received order's delivery already adds stock; recording the same delivery again through **Receive stock** would duplicate it.

Inventory Viewer accounts can inspect these records but cannot change stock or approve purchasing. **Inventory → History** shows receipts, usage, counts and movements for review.

## 8. Generate reports and review attribution

Open **Reports & closing**, or **Inventory reports** for inventory-only roles. Select the report, date range and optional staff filter, then select **Generate report**. Downloads use the currently displayed report; changing filters requires another generation.

| Report | What it shows |
| --- | --- |
| Sales summary | Sales, discounts, refunds, payment methods and items sold |
| Transactions and exceptions | Orders, payment entries, receiving cashier, references and cancellations |
| Stock movement and counts | Movements and count participants within the selected dates, plus clearly labeled current stock/expiry/reorder snapshots |
| Dining and kitchen service | Table visits, Unli groups, preparation and refill activity |
| Staff activity | Who executed the recorded operations and when |

Check the report's staff-filter explanation. For example, a sale follows the employee who received payment, while an inventory stock snapshot remains café-wide. A stock report date range does not turn the current-balance section into a historical stock snapshot. CSV and print/save-PDF output include the authorized report details.

## 9. Close the business day

The owner or lead opens the day's closing view after orders, payments, service and table work are resolved. Review the figures and any blockers, enter the counted cash and follow the displayed explanation/approval process if there is a difference. Refresh changed figures before confirming. A closed day's saved figures remain part of the history.

The sample stock preparation does not create customer sales, cash collections or a business day. Inventory examples alone do not create sales totals for the sales/closing exercise.

## 10. Maintain My account

Open **My account** to maintain your own details. Optional contact fields include a contact number and emergency-contact name, relationship and number. They are profile information, not a second login method.

When changing a password, supply the required current-password confirmation and matching new passwords of 6–15 characters. Use the eye controls when checking the entries. Existing longer passwords remain usable for sign-in until changed.

An owner manages employee roles and status through **Staff access**. Sensitive actions may ask the owner to confirm their current password; after that confirmation, review the retained form and submit the intended action again if requested. Sign out when finished on a shared device.

## 11. Finish with the teacher accounts

The published role logins are restricted to the supported development/demo configuration and saved demo billing profile. After the presentation, the host can run `sh setup-teacher-accounts.sh --disable` from the existing host folder to deactivate only those six accounts and revoke their access. Another usable owner outside the teacher set must remain. Their identities and operational history are retained. Re-running setup preserves changed passwords/roles and inactive accounts; it does not restore the published credentials. An authorized owner can separately manage account status through the normal Staff access workflow. See [Teacher accounts](TEACHER_ACCOUNTS_v0.7.11.md) for commands for a separate or named demo.

## 12. Record an evaluation result

For each teacher exercise, record **Passed**, **Failed**, **Blocked** or **Not run**, the role used, record IDs, expected result and observed result. Screenshots should show the relevant interface without credentials or private contact data. Check actual inbox delivery and the intended laptop/tablet separately from automated source tests. [Verification](VERIFICATION_v0.7.11.md) states what was checked for the release.
