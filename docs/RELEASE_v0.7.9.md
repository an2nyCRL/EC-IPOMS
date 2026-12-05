# EC-IPOMS v0.7.9 — classroom inventory and owner walkthrough

This release adds an **optional fictional inventory dataset** and a direct walkthrough for the teacher's Business Owner account test. It includes the complete v0.7.8 application and its earlier fixes.

## Inventory the teacher can use

The new loader adds seven clearly labeled Sample items, two fictional suppliers, nine batches and two purchase orders. Examples cover usable and soon-expiring stock, multiple batches, low-stock recommendations, explicitly nonperishable cups, expired stock, an approval request and a delivery received in part.

The initial supported stock value is **₱2,870**. An additional **1,000 mL of expired milk** is deliberately an uncosted opening-count correction. The ₱1,800 restocking request awaits approval; the ₱1,000 cups order has 100 of its 400 pieces received. These are illustrative classroom records, not the café's actual inventory, prices or supplier commitments.

Run `load-classroom-inventory.sh` explicitly after an active owner exists. It supports the current classroom host and a selected separate owner demo. The chosen app must already be running the updated version. Ordinary installation and updating do not load samples.

The loader uses normal stock, batch, count and purchasing services in one transaction. A failure rolls back the entire load. All sample actions name the selected existing owner and are labeled as classroom records. The command creates no accounts and sends no messages. Production configuration and real billing mode are refused.

Existing inventory items and their balances are preserved. A repeated successful load returns the original manifest, including its Manila load date and record references. It does not replenish stock, replace dates, duplicate purchasing records or undo the teacher's changes. Sample transactions appear in the selected database's ordinary reports; use the isolated demo to keep those figures separate from the existing café.

## Business Owner demonstration

The new [Teacher walkthrough](TEACHER_WALKTHROUGH_v0.7.9.md) puts the two cases side by side:

- **Current deployed café:** an existing owner uses **Staff access → Owners → Invite owner**; the teacher follows the email link and creates their own account.
- **Genuine first owner:** prepare a separate owner demo at `http://localhost:8092`, select the teacher's real mailbox locally, then let the teacher complete **Set up Business Owner account** from its homepage. Setup itself creates no owner.

The existing café owner is retained. First-owner setup stays closed after the installation is claimed. A separate demo uses its own database, keys and accounts; its localhost email links must be opened on the hosting Mac. Registration and recovery use five-minute email links. New passwords remain **6–15 characters**.

## Scope and verification

No existing inventory, purchasing, authentication or interface service is changed. All frontend files and stylesheets are byte-identical to v0.7.8. The supplied receiving QR, database migrations and corrected course SDD are preserved. A separate [SDD change note](SDD_CHANGE_NOTE_v0.7.9.md) describes current behavior without reformatting the document.

The [verification guide](VERIFICATION_v0.7.9.md) records the focused sample-data tests and relevant inventory/owner/password regressions, plus simulated launcher tests. These checks do not claim that the current website was deployed or that real email was delivered.

## Read next

- [Teacher walkthrough: owners and inventory](TEACHER_WALKTHROUGH_v0.7.9.md)
- [Update the existing installation](../UPDATING_v0.7.9.md)
- [Full first-owner demo instructions](OWNER_DEMO_v0.7.9.md)
- [Owner invitation, access removal and last-owner protection](OWNER_ACCOUNTS_v0.7.9.md)
- [Manual GitHub upload](GITHUB_UPLOAD_v0.7.9.md)

The ZIP contains source and instructions. Applying it and explicitly loading the samples on the hosting Mac are still required to change that installation.
