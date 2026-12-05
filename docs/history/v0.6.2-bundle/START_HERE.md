# Start here — EC-IPOMS v0.6.2

## Update the installation you already use

**Use the one complete source ZIP.** It includes the required `deploy/fresh/bootstrap.yaml` and the rest of the existing project, so you do not need to guess which files changed. Read [UPDATING_v0.6.2.md](UPDATING_v0.6.2.md) before running it.

1. Finish orders and kitchen work, review/collect leftover penalties, release all dining groups, and close the business day.
2. Save a private copy of the existing folder. Extract the ZIP into a temporary folder.
3. Merge the **contents inside the extracted EC-IPOMS folder** into the existing EC-IPOMS folder. Replace matching source files and merge directories. Preserve the existing `.env`, the entire `storage` directory and installed private files. Do not replace the whole directory or nest another EC-IPOMS folder inside it.
4. Keep Docker Desktop and the existing database running. Open a terminal in that same existing project folder.
5. Run the updater below. It checks and backs up the existing installation, adds migration 009, prepares proposed stock definitions without quantities, and retires the old POS Controls services.
6. Open the same saved HTTPS address and fully refresh the browser. Existing accounts, Gmail configuration and recorded data remain.

### Windows PowerShell

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\upgrade-system.ps1 -Check
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\upgrade-system.ps1
```

### macOS/Linux

```sh
sh upgrade-system.sh --check
sh upgrade-system.sh
```

The automatic updater supports a completed `ec-ipoms-clean-demo` installation with migration 007 or later. It refuses an unknown project, missing original volume, changed private identity or unfinished business work. Do not resolve an error by deleting data, generating keys or running seed/fresh-install commands. A backup verification checks transfer integrity; restoration must be tested separately.

## Everyday workflows

| Task | Where / how |
|---|---|
| Open the system each morning | Turn on the hosting laptop, connect its network, open Docker and use the saved installation start script. |
| Use a phone or tablet | Open the saved café HTTPS address while the host runs. The device is a browser client. |
| Food and drinks | Point of sale → Food or Drinks → applicable category/size/temperature filters. |
| Temporarily unavailable item | Menu → availability; add an optional reason such as “No milk.” Stock does not automatically hide menu items. |
| Receive a delivery | Inventory → Receive stock; select/type supplier and optionally attach a receipt photo. |
| Record preparation consumption | Inventory → Use stock; select Usage and enter the actual base-unit quantity and reason. |
| Record spoiled/discarded stock | Inventory → Use stock; select Waste. This records a distinct reason and ledger movement. |
| Compare the shelf with records | Inventory → Count. Counts are observations; balance corrections keep their protected review. |
| Review stock history | Inventory → Receiving, Usage & waste, Counts or Movements. View-only dialogs have one Close action. |
| Leftovers after two hours | Dining sessions → Record leftovers, or Penalties → Record leftovers. A served group remains eligible until release. |
| Finish a table group | Review leftovers, collect any assessment, finish kitchen work, then release that group. Other groups at the table remain. |
| Review a customer copy | Order history → saved payment summary → Download PDF / optional customer QR. |
| Personal access | My account; employee accounts and PINs remain individual. |

## What the initial inventory means

The proposed list covers purchased ingredients and packaging, including raw chicken/wings, uncooked rice, milk tea powders, frozen boba, cups, lids and straws. Definitions start at **zero stock**. They are suggestions to review, not confirmed recipes or deliveries. Rename/edit unused definitions, add missing items, archive unnecessary zero-balance items, set useful reorder thresholds, then record actual deliveries or reviewed opening counts. A zero reorder threshold means alerts are off.

Previously used cooked-rice or bottled-drink records are retained with their original names, units, balances and history. They are not converted into raw rice or silently erased. Historical recipe mappings remain stored but do not drive new payments, preparation, refills or menu availability.

## Deployment and a separate new installation

The café laptop is the server. Docker hosts the app, database, proxy and mail worker; Android tablets/phones open the site in a browser. A URL cannot start a powered-off host. POS Controls has been removed. See [HOST_STARTUP.md](docs/HOST_STARTUP.md).

For an entirely separate empty installation use [CLEAN_INSTALL.md](CLEAN_INSTALL.md). This is not the upgrade path. Same-network access is described in [DEPLOYMENT_LAN.md](docs/DEPLOYMENT_LAN.md); classmates outside that network use the configured remote HTTPS address from [REMOTE_ACCESS.md](REMOTE_ACCESS.md).

One business Gmail sender handles invitations, verification codes and password recovery. Employees do not each need an App Password. Preserve the existing worker configuration; [MAIL_SETUP.md](docs/MAIL_SETUP.md) covers a new sender. No new live Gmail delivery was tested for this release.

The café's owner-reported non-VAT treatment and saved summaries remain. New refunds and attendance remain excluded. Current evidence and remaining deployment checks are in [VERIFICATION_v0.6.2.md](docs/VERIFICATION_v0.6.2.md).
