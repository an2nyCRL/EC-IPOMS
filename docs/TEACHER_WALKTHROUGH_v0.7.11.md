# Teacher walkthrough — EC-IPOMS v0.7.11

This guide covers **account creation, shared sample inventory and representative café workflows**. Update the existing classroom host using [UPDATING_v0.7.11.md](../UPDATING_v0.7.11.md), or prepare a separate owner demo from the clean release. Sample inventory is prepared automatically during a supported demo update or after the first owner signs in to a fresh demo. For screen-by-screen operation, use [User guide](USER_GUIDE_v0.7.11.md).

## Ready-made accounts for the six role tests

The full credential table is in [Teacher accounts and passwords](TEACHER_ACCOUNTS_v0.7.11.md) and directly in the repository README. After applying v0.7.11 and starting the existing classroom system, the host runs:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-teacher-accounts.sh
```

This prepares `teacherowner`, `teacherlead`, `teachercashier`, `teacherkitchen`, `teacherstock` and `teacherviewer`. Use their published passwords on the ordinary sign-in page. The existing owner and all existing records are retained. The ordinary update does not create these public accounts until this separate setup is requested.

The role fixtures are already approved and use synthetic email addresses. They let the teacher begin operational tests without registering six real mailboxes. Genuine registration, invitation and recovery tests still use separately created accounts with real mailboxes. Actions identify the signed-in role account; use individual accounts to distinguish individual people. Repeat setup preserves subsequent changes and does not reset passwords or reactivate accounts.

## 1. Choose the owner-account demonstration

| What the teacher wants to test | Where to do it | Starting point |
| --- | --- | --- |
| Create an additional Business Owner | The existing café if genuine first-owner setup is complete; otherwise the separate registered-owner demo | An existing owner sends an invitation to the teacher's real email. |
| Create the very first Business Owner from the homepage | Separate demo at **http://localhost:8092** on the hosting Mac | Prepare a new, isolated demo and select the teacher's email during setup. |

The current café already has an owner, so public first-owner setup is closed there. **Keep that account.** Deactivating it does not reopen setup. An invitation is the normal way to add another owner after genuine first-owner setup is complete. An older `demoowner` showcase may still require that setup before the Owners page allows invitations or removal. Demonstrate those exercises in the separate owner demo after its real owner registers. That separate installation also demonstrates first-owner registration without changing the café's accounts or history.

### A. Additional owner after genuine first-owner setup

1. Use an installation whose genuine first-owner setup is complete. Sign in as its existing Business Owner, or as `teacherowner` after the host has prepared the teacher accounts there. Open **Staff access → Owners → Invite owner**. If the older deployed showcase requests first-owner setup, perform section B first in the separate demo, then return to this exercise there.
2. Enter the teacher's email in **Owner's email address** and provide a **Reason for this change**, such as “Teacher evaluation of owner account creation.”
3. Select **I trust this person with full Business Owner access.**, then **Send owner invitation**. If asked for your current password, confirm it, review the retained form and submit the invitation again.
4. The teacher opens the newest email link and finishes within **five minutes of the link being issued**. For a new email address, enter a full name, an available username, a matching **6–15-character password** and confirmation, then acknowledge the owner access.
5. Sign in with the new account and open **Staff access → Owners**. The account should appear as an active owner. The invitation also remains in the invitation history.

For an existing active, verified employee, acceptance uses that person's current password and grants owner access to the same account. Pending or inactive accounts must be handled through their existing account workflow first. Every Business Owner has full authority over this café.

Real email delivery requires working SMTP settings and a running mail worker. A queued request is not proof of inbox delivery. If the link expires, send a new invitation and use the newest link. Full instructions, including removing owner access while another usable owner remains, are in [Business Owner accounts](OWNER_ACCOUNTS_v0.7.11.md).

### B. First owner from the homepage in a separate demo

Use the Mac on which the teacher will demonstrate registration. Start Docker Desktop. Extract the complete release to `~/Downloads/EC-IPOMS-v0.7.11`. Make a separate working copy with the following command; it refuses an existing destination or a release folder that already contains installation state.

```sh
(
  set -eu
  ECIPOMS_DEMO_SOURCE="$HOME/Downloads/EC-IPOMS-v0.7.11"
  ECIPOMS_DEMO_COPY="$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
  test -f "$ECIPOMS_DEMO_SOURCE/setup-owner-demo.sh"
  for ECIPOMS_DEMO_STATE in storage .env; do
    test ! -e "$ECIPOMS_DEMO_SOURCE/$ECIPOMS_DEMO_STATE"
    test ! -L "$ECIPOMS_DEMO_SOURCE/$ECIPOMS_DEMO_STATE"
  done
  test ! -e "$ECIPOMS_DEMO_COPY"
  test ! -L "$ECIPOMS_DEMO_COPY"
  mkdir "$ECIPOMS_DEMO_COPY"
  ditto "$ECIPOMS_DEMO_SOURCE" "$ECIPOMS_DEMO_COPY"
)
```

Replace `TEACHERS_REAL_EMAIL` below with the address the teacher can open. This example reads the existing café's working SMTP sender configuration; it does not modify that file or create an owner account.

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
sh setup-owner-demo.sh \
  --owner-email "TEACHERS_REAL_EMAIL" \
  --smtp-from "$HOME/Documents/EC-IPOMS-v0.6.3/storage/private/worker.env"
```

If that sender file does not contain working SMTP settings, follow the private sender-file instructions in [First-owner classroom demo](OWNER_DEMO_v0.7.11.md) before setup. Keep sender passwords out of command arguments and the repository. The first build needs internet access.

The teacher can now perform the actual account creation:

1. On this Mac, open **http://localhost:8092** in a dedicated private browser window.
2. Choose **Set up Business Owner account**. Enter a full name, username and the **exact email address selected during setup**. Select **Send verification link**.
3. Open the email on this Mac and copy the newest link into the same demo browser window. Complete the password form within **five minutes of issuance**, with a matching **6–15-character password** and confirmation.
4. Sign in and open **Staff access → Owners**. Check the new owner's details and the last-owner protection. Public first-owner setup closes after this account is created.
5. Open **Inventory → Stock** and search **Sample**. This first successful owner sign-in prepares the fictional stock automatically; no separate load command is required.

The demo has its own database. Before registration it has no owner, employee accounts, orders or opening stock; the café catalog and tables are available. Only the configured email can claim the first owner. Sample inventory appears after that owner signs in, so the first-owner demonstration remains genuine.

After this real owner exists, the host may prepare all six role fixtures in this separate demo:

```sh
sh setup-teacher-accounts.sh --owner-demo
```

Run it from the same demo working folder and use `--name NAME` for a named demo. The credentials are the published table in [Teacher accounts](TEACHER_ACCOUNTS_v0.7.11.md). This optional step follows first-owner registration; it does not replace that registration or create the first owner.

**This address is local to the hosting Mac.** Opening a `localhost` email link on a phone or another computer does not reach this demo. The current deployed URL continues to use the existing café. Keep the demo and regular café in separate browser sessions.

To stop the demo, run this from its working folder:

```sh
sh stop-owner-demo.sh
```

To resume the same demo later:

```sh
sh start-owner-demo.sh
```

Stopping preserves its accounts and data. To repeat first-owner registration from the beginning, use a **new named demo** following the full owner-demo guide; do not delete the café owner or reset its database.

## 2. Use the automatically prepared classroom inventory

For the existing classroom host, completing the v0.7.11 update prepares the samples when a usable owner exists. For a newly installed owner demo, complete the owner registration above and sign in. The samples are prepared during successful owner sign-in before the signed-in application opens. You do not need to run a load command or select a username.

**Inventory is shared café data.** Every active account authorized for inventory can read the same sample items and quantities: Business Owner, Lead Operator, Inventory Staff and Inventory Viewer. The old manual loader's username recorded who performed that setup; it never restricted the stock to that account. Cashier and Kitchen Staff retain their own role scopes.

Previously loaded v0.7.9 samples are recognized. Updating, restarting or signing in again preserves all later usage, waste, edited items, expiry dates and purchase progress. It does not replenish stock or repeat a delivery. The samples are enabled for supported development/demo billing configurations, not production or real billing.

Automatic sample setup is identified in its setup/audit record; later stock actions record the actual staff member performing them. If preparation fails during owner sign-in, the account still signs in and the owner sees a notice. Sign out/sign in as an owner to retry. If the notice persists, ask the host maintainer to review the setup issue. A repeated successful preparation preserves the same saved records.

These are **fictional classroom quantities, prices, expiry dates and suppliers**. Each new item begins with **Sample —**; original inventory items remain intact. Sample movements appear in the ordinary inventory and activity reports. Use the separate demo when the café's report totals should remain separate from the exercise.

The first successful preparation date is **D**, using Manila time. Dates below remain relative to that original date and age normally; they do not move forward on each update. Already-loaded samples may therefore show changed balances or more expired stock when the teacher tests them later.

## 3. Check the sample records

Sign in and open **Inventory → Stock**. Search for **Sample**. The first successful load adds these seven items; the table shows their initial values before any classroom edits.

| Item — all prefixed “Sample —” | Physical stock | Expiry batches | Fictional unit cost | Reorder level / target |
| --- | ---: | --- | ---: | ---: |
| Raw chicken wings | 6,000 g | 2,000 g at D + 3; 4,000 g at D + 14 | ₱0.25/g | 2,000 / 10,000 g |
| Fresh milk | 3,000 mL | 1,000 mL at D + 2; 2,000 mL at D + 7 | ₱0.10/mL | 2,000 / 6,000 mL |
| Classic milk tea powder | 1,200 g | D + 90 | ₱0.30/g | 500 / 3,000 g |
| Frozen boba | 800 g | D + 45 | ₱0.20/g | 1,000 / 4,000 g |
| Coffee beans | 500 g | D + 30 | ₱0.60/g | 1,000 / 3,000 g |
| Plastic cold-drink cups, 16 oz | 100 pieces | No expiry | ₱2.50/piece | 150 / 500 pieces |
| Expired milk | 1,000 mL | D − 1; none usable | **Uncosted** | 0 / 0 mL |

The sample suppliers are **Sample Cold Storage Supply** and **Sample Cafe Supply**. Open **Inventory → Suppliers** to inspect them.

Open **Inventory → Purchasing**. Two sample purchase orders are included. Inspect their sample supplier names and classroom notes to identify them:

| Initial status | Requested supplies | Estimated total | Delivery position |
| --- | --- | ---: | --- |
| **Awaiting approval** | 2,000 g coffee beans and 2,000 g milk tea powder | ₱1,800 | Expected D + 3; no received stock |
| **Partly received** | 400 cups | ₱1,000 | 100 already received; 300 still incoming; expected D + 3 |

The 100 received cups are the same 100 shown in Stock. They are not a second opening balance. Initial known sample stock value is **₱2,870**, plus **1,000 mL of uncosted expired milk**. That milk is a fictional opening-count correction with no purchase-cost evidence; do not treat its unknown value as zero cost or describe the known-value subtotal as the complete inventory value.

## 4. Inventory test sequence

Perform these steps on the sample items. Results below assume the first-load quantities have not already been changed. Date-sensitive examples are best demonstrated on the load date, before the fresh batches expire.

1. **Search and shared access:** Type `chicken` continuously in **Stock → Search items**. The field should retain focus and the caret while matching items update. Try deleting and replacing text. Sign in as another inventory-authorized account in a separate browser session and confirm the same stock is visible. An Inventory Viewer can inspect it but cannot save stock changes.
2. **Expiry and usable stock:** Open **Batches & expiry** and select **Show → Expired**. The sample expired milk should appear. It contributes to physical stock but has no usable stock. Its **Used in preparation** option is unavailable; **Record waste** is available for a fictional disposal. Leave it in place until the expiry example has been assessed.
3. **Earliest-expiry use:** In **Stock**, find sample chicken wings and choose **Record use or waste → Used in preparation**. Enter **500 g** and a classroom reason. Select **Record stock use**. Physical stock becomes **5,500 g**; in **Batches & expiry**, the D + 3 batch falls to **1,500 g**, while the D + 14 batch stays at **4,000 g**.
4. **Purchase approval:** In **Purchasing**, inspect the **Awaiting approval** sample request, then choose **Approve → Approve request**. Coffee and powder appear as incoming quantities after approval; physical stock stays unchanged until a delivery is recorded. The purchasing controls record the classroom workflow; they do not contact a supplier.
5. **Complete a partial delivery:** On the sample cups order, choose **Receive delivery**. Enter **300** cups, today's receiving date and a fictional batch label. Cups are already configured with no expiry; the form explains that policy. Select **Save delivery**. The order becomes **Received**, cups become **400 on hand**, and its incoming balance becomes **0**. Do not also record those same cups through the separate **Receive stock** action.
6. **Review who did what:** Open **Inventory → History** and inspect the executing person's name and reason. In **Reports**, generate **Stock movement and counts** and **Staff activity** for a date range including the sample load and the teacher's actions. Confirm the named staff, quantities, expiry/reorder information and sample descriptions; export a report if needed.

For another clean run with the original quantities and a new date D, create a new isolated owner-demo profile and complete its owner registration/sign-in. Automatic preparation supplies the new profile's samples. Reusing an existing profile preserves the exercise already performed.

## 5. Evaluate the other roles and café workflows

Use the six prepared teacher logins for the operating-role tests. To evaluate actual employee onboarding, create additional accounts through **Create employee account**, verify each real mailbox and have the owner approve the final role in **Staff access**. Use individual accounts when the recorded actions must distinguish individual people; a shared teacher login identifies its role account. After genuine first-owner setup is complete, an eligible existing employee can be invited to ownership through the separate owner invitation workflow; public role selection does not grant ownership.

| Exercise | Role and steps | Expected result |
| --- | --- | --- |
| Account validation | Submit blank login fields; check password reveal, mismatched passwords and new-password lengths outside 6–15 characters | Clear field errors; rejected invalid passwords; no SMS-code requirement |
| Email recovery | Request a reset for a personal test account, follow the latest link within five minutes and sign in again | New password works; expired/replaced links do not |
| Open the day | Owner/lead opens **Reports & closing** and records a classroom opening float | Payments can be recorded for the open day; float is separate from revenue |
| Regular table sale | Cashier selects a table, adds a food/drink item, saves/reviews it and records a classroom cash payment | Correct saved quantities, tender/change, customer copy and receiving cashier |
| Add another order | Cashier chooses **Add order** on the same occupied table | Both orders stay linked to that visit; an Unli timer is not restarted |
| Unli first serving | Cashier orders one diner, selects two distinct flavors and pays; staff register the diner name | Each selected flavor adds three pieces, giving six pieces for the first serving |
| Kitchen handoff | Kitchen Staff prepares that initial batch, then staff confirm the selected diner's actual handoff | The two-hour timer starts on handoff; kitchen financial values remain withheld |
| Refill | Cashier or kitchen selects eligible diners and requests allowed three-piece portions; kitchen prepares and serves them | The correct diners, portions and responsible staff appear in service history |
| Finish dining | Authorized staff end the diner/group, resolve charges and service work, then release the group/table | Unfinished work blocks release; resolved visits return to available |
| Profile details | Each account saves optional contact/emergency-contact details in **My account** | Validation and saved values are consistent; contact details do not become login codes |
| Reports and closing | Owner/lead generates Sales summary, Transactions and exceptions, Stock movement and counts, Dining and kitchen service, and Staff activity; review closing | Dates and responsible staff match saved records; inventory-only roles see only their permitted reports |

Use [User guide](USER_GUIDE_v0.7.11.md) for full operating steps, report-filter explanations and handling interrupted saves. For GCash, preview the QR and verification fields without assuming that showing/scanning it proves payment. Use classroom cash entries for the sample sale instead of sending real funds for a UI demonstration.

## 6. Record results for the presentation

Mark each exercise **Passed**, **Failed**, **Blocked** or **Not run**. Record the role, steps, expected result, observed result and relevant order, purchase, session or count ID. Include screenshots without credentials or private contact details. A prepared dataset and passing automated tests do not pre-mark the teacher's manual exercises as passed.

## 7. Finish the shared-login evaluation

From the existing host folder, run `sh setup-teacher-accounts.sh --disable` to deactivate the six prepared teacher accounts and revoke their access while retaining staff/history records. A usable owner outside the six-account set must remain. In a separate demo, include `--owner-demo` and its `--name NAME` when applicable. Repeating setup does not reactivate disabled teacher accounts. Full instructions are in [Teacher accounts](TEACHER_ACCOUNTS_v0.7.11.md).

## What still needs a real classroom check

The guide and automated checks do not demonstrate delivery to the teacher's real inbox or establish that the Mac's Docker services and deployed URL are running. Before the presentation, confirm the chosen installation opens, its actual email link arrives and the teacher can complete registration within five minutes. The release does not itself update the currently deployed site.
