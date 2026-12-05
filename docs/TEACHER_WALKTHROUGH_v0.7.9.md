# Teacher walkthrough — EC-IPOMS v0.7.9

This guide covers **creating a Business Owner account** and **testing inventory with fictional records**. To load samples into the existing café, update its hosting Mac first using [UPDATING_v0.7.9.md](../UPDATING_v0.7.9.md). A separate owner demo uses the clean v0.7.9 release and does not require updating the existing café. The inventory loader requires the selected installation to be running the same version as these files.

## 1. Choose the owner-account demonstration

| What the teacher wants to test | Where to do it | Starting point |
| --- | --- | --- |
| Create an additional Business Owner for the existing café | [Current deployed site](https://ec-ipoms-fresh-host.tail647e8c.ts.net/) | An existing owner sends an invitation to the teacher's real email. |
| Create the very first Business Owner from the homepage | Separate demo at **http://localhost:8092** on the hosting Mac | Prepare a new, isolated demo and select the teacher's email during setup. |

The current café already has an owner, so public first-owner setup is closed there. **Keep that account.** Deactivating it does not reopen setup. An invitation is the normal way to add another owner; a separate installation demonstrates first-owner registration without changing the café's accounts or history.

### A. Additional owner on the current deployed site

1. Sign in as an existing Business Owner. Open **Staff access → Owners → Invite owner**.
2. Enter the teacher's email in **Owner's email address** and provide a **Reason for this change**, such as “Teacher evaluation of owner account creation.”
3. Select **I trust this person with full Business Owner access.**, then **Send owner invitation**. If asked for your current password, confirm it, review the retained form and submit the invitation again.
4. The teacher opens the newest email link and finishes within **five minutes of the link being issued**. For a new email address, enter a full name, an available username, a matching **6–15-character password** and confirmation, then acknowledge the owner access.
5. Sign in with the new account and open **Staff access → Owners**. The account should appear as an active owner. The invitation also remains in the invitation history.

For an existing active, verified employee, acceptance uses that person's current password and grants owner access to the same account. Pending or inactive accounts must be handled through their existing account workflow first. Every Business Owner has full authority over this café.

Real email delivery requires working SMTP settings and a running mail worker. A queued request is not proof of inbox delivery. If the link expires, send a new invitation and use the newest link. Full instructions, including removing owner access while another usable owner remains, are in [Business Owner accounts](OWNER_ACCOUNTS_v0.7.9.md).

### B. First owner from the homepage in a separate demo

Use the Mac on which the teacher will demonstrate registration. Start Docker Desktop. Extract the complete release to `~/Downloads/EC-IPOMS-v0.7.9`. Make a separate working copy with the following command; it refuses an existing destination or a release folder that already contains installation state.

```sh
(
  set -eu
  ECIPOMS_DEMO_SOURCE="$HOME/Downloads/EC-IPOMS-v0.7.9"
  ECIPOMS_DEMO_COPY="$HOME/Documents/EC-IPOMS-owner-demo-v0.7.9"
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
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.9"
sh setup-owner-demo.sh \
  --owner-email "TEACHERS_REAL_EMAIL" \
  --smtp-from "$HOME/Documents/EC-IPOMS-v0.6.3/storage/private/worker.env"
```

If that sender file does not contain working SMTP settings, follow the private sender-file instructions in [First-owner classroom demo](OWNER_DEMO_v0.7.9.md) before setup. Keep sender passwords out of command arguments and the repository. The first build needs internet access.

The teacher can now perform the actual account creation:

1. On this Mac, open **http://localhost:8092** in a dedicated private browser window.
2. Choose **Set up Business Owner account**. Enter a full name, username and the **exact email address selected during setup**. Select **Send verification link**.
3. Open the email on this Mac and copy the newest link into the same demo browser window. Complete the password form within **five minutes of issuance**, with a matching **6–15-character password** and confirmation.
4. Sign in and open **Staff access → Owners**. Check the new owner's details and the last-owner protection. Public first-owner setup closes after this account is created.

The demo has its own database and starts with no owner, employee accounts, orders or opening stock. Its café catalog and tables are available. Only the configured email can claim the first owner.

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

## 2. Load the fictional inventory after an owner exists

Choose **one** command below for the installation being tested. Replace `YOUR_OWNER_USERNAME` with an active Business Owner's username in that installation. The command does not need their password and creates no accounts. It records the setup actions under the selected owner's identity and clearly labels the records as samples.

**Existing classroom café** — after updating and starting it normally:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh load-classroom-inventory.sh \
  --owner-username "YOUR_OWNER_USERNAME" \
  --confirm-demo
```

**Separate first-owner demo** — after completing the registration above:

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.9"
sh load-classroom-inventory.sh \
  --owner-demo --name default \
  --owner-username "YOUR_OWNER_USERNAME" \
  --confirm-demo
```

For a named demo, replace `default` with its name. Omitting `--name` selects `default`. The loader checks the selected profile and running version. It does not start, rebuild, stop or reset an installation.

These are **fictional classroom quantities, prices, expiry dates and suppliers**. Each new item begins with **Sample —**; original inventory items remain intact. Sample movements appear in the ordinary inventory and activity reports. Use the separate demo when the existing café's report totals should remain separate from the exercise.

Loading the samples again makes **no changes**: it does not replenish stock, replace dates, recreate the purchase orders or undo the teacher's edits. The first successful load date is saved as **D**, using Manila time, and is printed by the loader. Dates below remain relative to that original date; they do not move forward on each run.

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

Open **Inventory → Purchasing**. Two sample purchase orders are included; use the references printed by the loader to identify them:

| Initial status | Requested supplies | Estimated total | Delivery position |
| --- | --- | ---: | --- |
| **Awaiting approval** | 2,000 g coffee beans and 2,000 g milk tea powder | ₱1,800 | Expected D + 3; no received stock |
| **Partly received** | 400 cups | ₱1,000 | 100 already received; 300 still incoming; expected D + 3 |

The 100 received cups are the same 100 shown in Stock. They are not a second opening balance. Initial known sample stock value is **₱2,870**, plus **1,000 mL of uncosted expired milk**. That milk is a fictional opening-count correction with no purchase-cost evidence; do not treat its unknown value as zero cost or describe the known-value subtotal as the complete inventory value.

## 4. Short teacher test sequence

Perform these steps on the sample items. Results below assume the first-load quantities have not already been changed. Date-sensitive examples are best demonstrated on the load date, before the fresh batches expire.

1. **Expiry and usable stock:** Open **Batches & expiry** and select **Show → Expired**. The sample expired milk should appear. It contributes to physical stock but has no usable stock. Its **Used in preparation** option is unavailable; **Record waste** is available for a fictional disposal. Leave it in place until the expiry example has been assessed.
2. **Earliest-expiry use:** In **Stock**, find sample chicken wings and choose **Record use or waste → Used in preparation**. Enter **500 g** and a classroom reason. Select **Record stock use**. Physical stock becomes **5,500 g**; in **Batches & expiry**, the D + 3 batch falls to **1,500 g**, while the D + 14 batch stays at **4,000 g**.
3. **Purchase approval:** In **Purchasing**, inspect the **Awaiting approval** sample request, then choose **Approve → Approve request**. Coffee and powder appear as incoming quantities after approval; physical stock stays unchanged until a delivery is recorded. The purchasing controls record the classroom workflow; they do not contact a supplier.
4. **Complete a partial delivery:** On the sample cups order, choose **Receive delivery**. Enter **300** cups, today's receiving date and a fictional batch label. Cups are already configured with no expiry; the form explains that policy. Select **Save delivery**. The order becomes **Received**, cups become **400 on hand**, and its incoming balance becomes **0**. Do not also record those same cups through the separate **Receive stock** action.
5. **Review who did what:** Open **Inventory → History** and inspect the executing person's name and reason. In **Reports**, generate **Stock movement and counts** and **Staff activity** for a date range including the sample load and the teacher's actions. Confirm the named staff, quantities, expiry/reorder information and sample descriptions; export a report if needed.

For another clean run with the original quantities and a new date D, create a new isolated owner-demo profile, complete its owner registration and load the samples there. A repeat load in an existing profile preserves the exercise already performed.

## What still needs a real classroom check

The guide and automated checks do not demonstrate delivery to the teacher's real inbox or establish that the Mac's Docker services and deployed URL are running. Before the presentation, confirm the chosen installation opens, its actual email link arrives and the teacher can complete registration within five minutes. The release does not itself update the currently deployed site.
