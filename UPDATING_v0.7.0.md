# Update an existing EC-IPOMS installation to v0.7.0

> For the current package, follow [UPDATING_v0.7.1.md](UPDATING_v0.7.1.md), which includes the concrete Mac source-copy commands and corrected updater behavior.

This release adds migrations **010_staff_access**, **011_inventory_operations** and **012_table_service**. The original migrations remain unchanged. Existing passwords, owner flags, stock balances, money, invoices, audit events and diner clocks are preserved. Existing unreleased Unli groups are linked to an additive table-visit record.

## Supported automatic update

The included `upgrade-system` scripts support the completed **ec-ipoms-fresh-063** Docker installation from v0.6.3, with its original private profiles and volumes. They support its saved LAN or remote profile. A differently named installation needs its matching deployment procedure; do not change project names to force this helper to accept it.

1. Finish or cancel pending orders, finish kitchen/refill work, settle remaining charges, release dining groups and close the business day.
2. Keep a private backup of the current source folder and its `.env` and `storage/private` directory. Keep the existing Docker volumes.
3. Extract the new package separately. Copy the **new release source** into the existing installation folder, retaining the original `.env` and `storage/private` files. The release intentionally contains no replacement private configuration.
4. Run the preflight in that existing folder. It builds the updated images and checks the saved installation without migrating or reseeding it.

macOS/Linux:

```sh
sh upgrade-system.sh --check
```

Windows PowerShell:

```powershell
.\upgrade-system.ps1 -Check
```

5. When the preflight succeeds, apply the update:

```sh
sh upgrade-system.sh
```

or:

```powershell
.\upgrade-system.ps1
```

The updater stops application writers, makes a private configuration backup and verified SQL dump, runs additive migrations, prepares missing supplied catalog definitions without reseeding transactions, checks the audit chain, and recreates the application/mail/proxy services against the saved database and address. It retains the original Docker project and tunnel state.

Do not run `setup-fresh`, `keys`, `seed-demo`, `seed-demo-owner`, `down -v` or volume deletion to update an existing installation. Do not replace the encryption keys or deployment epoch. Merely rebuilding the image is not sufficient for these schema changes.

## After the update

- Sign in using an existing verified account. Existing owners remain owners. Legacy non-owner administrator records do not acquire ownership; an owner can assign the correct employee role in **Staff access**.
- Review staff roles. Employees can now register themselves. An owner approves their actual workplace role after mailbox verification.
- Review stock batch dates. Historical balances remain intact and appear as unverified until actual labels/batches are recorded. Unknown expiry is excluded from usable stock; the update never invents expiry dates.
- Open **GCash QR**, upload the real owner-provided Receive Money image and enter its recipient label. Test the actual image in GCash before using it with a customer.
- Review suggested descriptions and drink sizes in **Menu**.
- Check a real registration and password-recovery email. The automatic worker uses the exact active application origin supplied by the updated Compose profile. For a custom/manual worker, configure its matching trusted `APP_ORIGIN` or explicit `--origin` option. Never copy new keys over the existing private worker file.
- Check tables, kitchen requests, the owner/lead closing page and staff-attributed reports on the intended devices.

For a separately managed production database, apply `php bin/console.php upgrade-check` and `migrate` with the original application configuration and an authorized migration DB configuration. Apply the additive grants in `deployment/privileges.example.sql` after migration; the runtime account should not receive schema-administration privileges. Keep the application unavailable during that reviewed host procedure.

## Interrupted update

If the updater stops before migration, correct the reported prerequisite and repeat it against the same folder. If it stops after writers were shut down, keep users out, retain the private backup path printed by the script, and investigate the exact failure before rerunning. Do not restore only an old source version over the newly migrated database: older code is not a rollback plan. Restore the matching database, source and private configuration together from a verified backup if rollback is necessary.

The source release was tested with a populated original v0.6.3 SQLite fixture. The real Docker/MySQL update, target-host backup restoration, SMTP delivery and remote device access still require checks on your host; see the verification guide.
