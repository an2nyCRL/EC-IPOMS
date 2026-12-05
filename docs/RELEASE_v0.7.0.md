# v0.7.0 feature and workflow guide

> Previous release guide. v0.7.1 includes the supplied receiving QR and further UI/UX and updater fixes. Read [the current release guide](RELEASE_v0.7.1.md) for those changes; the earlier missing-QR note below records the state of v0.7.0.

## Account access

The homepage has Sign in, Create employee account and Forgot your password. Set up Business Owner appears only when a trusted first-owner mailbox is configured locally and the installation has no claimed owner.

For a fresh installation, `setup-fresh.sh --host=YOUR_PRIVATE_IPV4 --owner-email=OWNER_EMAIL` (PowerShell: `-Address` and `-OwnerEmail`) selects that mailbox. It does not create the account or a default password. The owner opens the homepage, enters the exact configured email, follows its verification link, chooses a password and completes the one-time claim. A visitor cannot make themselves owner by selecting a role or modifying a request. The first successful claim closes public owner setup.

Employees enter their name, username, mailbox and requested work role. Their email link lets them choose their own password. The resulting account waits for a Business Owner to approve its role in Staff access. This removes the invitation prerequisite while retaining a trusted employment/access decision. Owner permission is never an employee role choice. Role changes and deactivation invalidate existing sessions and PIN access.

Verification, reset and email-change links are random, hashed in the database, purpose-bound, single-use and valid for 300 seconds. A new request invalidates the earlier link for that operation. Opening the link does not consume it; the final form is a CSRF-protected POST, so ordinary mail link previews do not complete a change. Forgotten-password requests use a generic response and rate limits. Successful recovery revokes existing sessions and terminal PINs. Stored optional legacy authenticator credentials are preserved.

All normal forms use “Password.” Blank username and password errors use the same inline component. Password fields include show/hide icons, matching checks and consistent feedback. Password creation accepts 15–64 characters, including spaces. This follows NIST's minimum for password-only authentication and its support for at least 64-character passwords; a six-character minimum and fifteen-character ceiling would weaken the account boundary and prevent stronger passwords. There is no forced periodic password change or arbitrary mixture of symbols/capitals.

My Account includes full name, contact phone, emergency-contact name, relationship (such as parent, spouse or sibling) and emergency phone. These optional details are encrypted, readable by the person and owners, and excluded from general activity reports. Password change requires the current password. Email change requires the current password, sends a link to the new address, notifies the previous address and revokes existing sessions on completion.

## Roles and supervision

| Role | Sales and payments | Table/diner service | Kitchen | Stock/purchasing | Reports | Staff/settings |
| --- | --- | --- | --- | --- | --- | --- |
| Owner | Full | Full | Full | Full and approvals | All | Full |
| Lead Operator | Yes | Yes | Yes | Manage; review another person's request/count | All operational | No owner/staff assignment |
| Cashier | Yes | Orders, handoff, refill requests and release | Service handoff only | None | No business revenue reports | Own account |
| Kitchen Staff | None | Named diners, initial handoff and refill work | Prepare/ready/serve | None | No revenue reports | Own account |
| Inventory Staff | None | None | None | Manage suppliers, items, batches, requests, receipt/use/waste; record counts | Stock only | Own account |
| Inventory Viewer | None | None | None | Read only | Stock only | Own account |

Permissions are checked again on the server from current stored roles, not trusted from the browser. Kitchen responses exclude order prices and payment data. Nonowners see only their own routine approval requests, not account-recovery or ownership payloads.

Sensitive owner actions use a recent password confirmation. Routine financial approvals keep the recorded reason and actual executor. A sole active owner can approve their own order-edit/cancellation or closing correction with an audited exception; this does not apply to discount identity review or ownership changes. Existing protected ownership ceremonies remain separate from ordinary employee approval.

## Table visits, orders and kitchen work

A table visit groups the checks for one occupied table. A regular meal can open a visit, and regular items or additional Unli packages can be added while that visit is running. In Tables & dining, select **Add order** on the table; the same action is available on an Unli group. Takeaway remains available for regular orders without a table.

Each paid Unli group retains its own package snapshot. Each named diner starts a two-hour clock only when their first serving is actually handed over. Adding drinks, another regular order or later Unli diners to the table does not restart anyone else's clock. Historical timers remain unchanged on upgrade.

Choose first wing flavors while building an Unli order. The stepper selector shows the total against six pieces per diner, prevents an extra click above the allocation, and offers an even split across selected flavors. Saved unpaid orders can edit that plan before payment. Successful payment copies the selected first batch into the kitchen queue atomically; the kitchen can adjust a pending batch if needed.

The kitchen workspace handles food/drink tickets and Unli initial batches/refills. Preparation, ready and handoff states identify the acting staff member. The active-diner view supports named handoffs and refill selection without exposing financial controls. Kitchen requests refresh periodically while no form is being edited.

A table is released explicitly after guests leave. Unpaid checks, unfinished food, live diners, unresolved charges or service holds prevent premature release. Releasing an expired group ends remaining active diner records at their original deadlines. The table becomes available when the visit closes; order/payment history stays attached to its completed visit.

## Menu and GCash

Food cards have short editable descriptions. Drinks have suggested serving labels such as 12 oz hot drinks, 16 oz cold drinks, 60 oz pitchers and 2 oz espresso. These are authorized sample descriptions/sizes, not measured specifications or allergy information. The café should review them in Menu. Menu prices and historical receipt snapshots are retained.

Under GCash QR, an owner can upload the actual Receive Money image as JPEG, PNG or WebP (maximum 2 MiB), preview it, set the recipient label, replace it or remove it. Checkout shows that image when GCash is chosen, alongside the amount due. The cashier must check the merchant's receiving account and enter its transaction reference before confirming collection. Displaying an image does not prove payment, and this release has no live GCash payment-provider callback.

The original owner-provided QR attachment was unavailable in this conversation. The release includes the upload/display feature and no invented QR. GCash's Personal QR guide allows a QR to be saved for future use and does not specify a five-minute lifetime for that Receive Money image. Its continuing validity depends on the actual code/account; test the uploaded image and regenerate it in GCash if necessary. This is separate from the application's five-minute account links.

## Inventory workflow

**1. Set up stock.** Assign the counting unit, low-stock threshold, target stock, preferred supplier, lead time and expiry policy. Food normally needs expiry dates; items such as packaging can explicitly have no expiry. The existing 101 proposed stock definitions still start at zero on a fresh installation. Receive real stock rather than adding fabricated opening quantities.

**2. Review existing batches.** An upgraded balance is retained as unverified until staff identify the physical batches. Record the actual batch/lot code and expiry, splitting the balance if several dates exist. Splitting does not change total stock. Expired, unknown and inappropriate undated stock is excluded from usable stock and reorder calculations.

**3. Purchase.** Create a supplier and a purchase request with items, quantities, costs and expected date. Submit it for Owner/Lead review, then record that it was ordered. A lead cannot approve their own request; an owner can approve an owner-created purchase in a small café. “Ordered” records a real staff action; the system does not contact the supplier or make a purchase automatically.

**4. Receive.** Receive the quantities actually delivered, with supplier reference and expiry information. A purchase can be partially received across several deliveries. Over-receipt and duplicate/replayed submissions are rejected or safely returned as the original result. Receipt, stock balance, batch and purchase-order progress are updated together.

**5. Use and waste.** Record stock used in preparation. The system selects eligible batches with the earliest expiry first. Record waste/damage/expiry separately with a reason; waste can remove stock that should no longer be used. Supplier/item archival keeps history and is blocked while conflicting open purchases exist.

**6. Count and review.** Record a physical count as an observation. Owner/Lead reviews the actual variance; a lead cannot review their own observation. If stock changed since the count, take a fresh count. Positive adjustments need actual batch/expiry information. Counts do not silently overwrite the ledger.

**7. Reorder.** Review usable stock, target, shortfall and approved incoming quantities. Use these suggestions to prepare a purchase, not as proof the supplier has accepted it.

Raw-material consumption remains manual, as in the project baseline. Menu sales/refills do not infer recipes or deduct imaginary ingredient quantities. Accurate recipe-based costing and automatic food costing would require the café's measured recipes, yields and costs.

## Reports and staff monitoring

| Report | Relevant data |
| --- | --- |
| Sales summary | Gross menu sales, discounts, historical refunds, net sales, separately identified penalties, payment methods, items sold, paid-order count and average ticket |
| Transactions and exceptions | Order creator, collecting cashier, actual correction/refund executor, order/payment/receipt references, reasons and cancellations |
| Stock movement and counts | Opening plus receipts minus use/waste plus adjustments equals closing; movement staff, counts, batch and reorder context |
| Dining and kitchen service | Regular visits, Unli groups, preparation/handoffs, refills and flavor demand |
| Staff activity | Authenticated operator, action, target, time, reason and sanitized operational detail |

Reports use Manila date boundaries and explain the staff filter's meaning. Inventory balances always reconcile all staff movements even when the detailed list is staff-filtered. CSV includes every section and row, with spreadsheet formula protection; Print / save PDF uses the browser. Closing keeps its original immutable snapshot and hash. New refunds remain deferred as in the baseline; historical refunds are reported correctly. Profit is not invented without measured ingredient costs.

The stock report separates the selected period's opening, movements and closing balance from **current** batch-expiry and reorder snapshots. Current sections show their generation time and are not changed by historical date or staff filters. Count records identify the person who counted, the reviewer and the person who applied the adjustment, with actual reasons and timestamps.

## Research used for the design

- NIST SP 800-63B-4, password requirements: https://pages.nist.gov/800-63-4/sp800-63b.html
- OWASP Forgot Password Cheat Sheet, token lifecycle and recovery controls: https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html
- Loyverse purchase orders and suppliers: https://help.loyverse.com/help/how-purchase-orders-and-suppliers
- Loyverse purchase-order autofill/reordering: https://help.loyverse.com/help/autofill-items-purchase-order
- Loyverse stock adjustments: https://help.loyverse.com/help/how-work-stock-adjustments
- Odoo expiry dates and FEFO: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/product_management/product_tracking/expiration_dates.html and https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/inventory/shipping_receiving/removal_strategies/fefo.html
- Loyverse sales-summary measures: https://help.loyverse.com/help/sales-summary-report-back-office
- GCash Personal QR: https://help.gcash.com/hc/en-us/articles/30379236648601-How-to-generate-a-personal-GCash-QR-code

These references informed the workflows. Their commercial products, service policies and external integrations are not reproduced or certified by this project.
