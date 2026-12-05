# Update an existing installation to v0.6.1

Use `upgrade-system.ps1` on the hosting Windows laptop or `upgrade-system.sh` on macOS/Linux. These scripts update the existing **`ec-ipoms-clean-demo`** Docker installation and retain its database, accounts, Gmail configuration and saved address. They select the saved remote profile when `storage/private/remote.prepared.json` exists; otherwise they use the saved LAN profile. Existing tablet controls remain enabled when their original enable marker is present.

This cumulative update supports the completed v0.5.2 fresh-install bundle with migrations through `007_service_control`, and the completed v0.6.0 installation already on `008_simple_operations`. A different project name, customized database connection, older release, missing volume or incomplete installation needs its own reviewed upgrade. The scripts stop instead of creating an empty replacement database.

## Owner-confirmed non-VAT correction

On 19 November 2026, the project user relayed the business owner’s confirmation that Eclissi Cafe is non-VAT. New Eclissi payment summaries now record non-VAT and calculate an eligible SC/PWD discount directly from the selling price, without removing VAT. This does not assert government verification or create registered invoice credentials.

`prepare-cafe` upgrades the recognized unconfirmed v0.6.0 café summary once. It also converts the exact unchanged fictional `defense-0.5.1` Eclissi VAT profile previously shipped by the project, after checking its known placeholder identity/registration fields; an edited or real tax profile does not qualify. It preserves paid records, saved snapshots, edited footer/numbering, accounts and private keys. A conflicting/custom or already registered billing profile is skipped with `review_needed`; read that result before concluding the tax profile changed. Reports classify old and new sales using their own saved profiles, so old unconfirmed summaries remain unconfirmed. No new schema migration is added beyond the existing 008.

## 1. Prepare the existing folder

1. Finish or cancel pending orders and kitchen work, release every unlimited-wings group, and close the business day. Wait for any tablet Start/Stop/Restart action to finish. The updater checks these conditions before downtime and again after stopping application writers.
2. Keep a private copy of the old source folder outside the working folder. It contains the original `.env` and `storage/private` credentials; do not send that copy to classmates or include it in a source ZIP.
3. Extract the supplied update into a temporary folder. Merge its source files into the **existing working EC-IPOMS folder**. Keep the original `.env`, the complete existing `storage` directory and its private files. Do not replace the whole existing folder with an empty extraction or use a folder-copy mode that deletes files absent from the update.
4. Open Docker Desktop and use Linux containers. The existing `ec-ipoms-clean-demo` database container must be running, with its original `ec-ipoms-clean-demo_ec_ipoms_mysql` volume. The updater does not start, recreate or rename the database. If necessary, start that existing database container in Docker Desktop before continuing.
5. Close other configuration editors and stop other people from changing records during the update. Do not make manual database edits in DBeaver while the backup and migration are running. Leave the existing tunnel and proxy containers alone.

Do not run `setup-fresh`, `keys`, seed commands, `docker compose down -v`, volume removal or a new project name during this update. Those commands are unnecessary for an existing installation. The updater does not invoke them.

## 2. Windows: run from the existing EC-IPOMS folder

Open PowerShell in the folder containing `upgrade-system.ps1`. First build and check without stopping the site or changing database contents:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\upgrade-system.ps1 -Check
```

If the check succeeds, run the actual update:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\upgrade-system.ps1
```

The execution-policy option applies only to that PowerShell process. It does not change the machine's saved policy. The script uses Docker's existing PHP tools; Windows PHP, Python and WSL are not required. Docker and its Compose plugin are required.

The Windows updater copies the dump using **`docker compose cp`**. It does not redirect SQL with `>` or `Out-File`, avoiding the text-encoding changes that older Windows PowerShell can introduce.

## 3. macOS/Linux: run from the existing EC-IPOMS folder

```sh
sh upgrade-system.sh --check
sh upgrade-system.sh
```

Both launchers use the same saved profile checks and backup verification helpers. The check option may build new images and create temporary, automatically removed CLI containers; it does not stop the running services, write application records, migrate or seed accounts.

## What the updater does

| Stage | Behavior |
|---|---|
| Confirm the installation | Checks the completed-install markers, fixed project, existing MySQL volume and the running database container's actual volume mount. A remote installation also needs its saved Tailscale state volume. Linked private paths and mismatched saved profiles are rejected. |
| Build before downtime | Builds the updated setup, app, mail and enabled control images while the old application containers continue running. The source ZIP contains no configured credentials; private files are excluded from the image build. |
| Read-only preflight | Uses the new source with the preserved mounted application profile. `upgrade-check` verifies migration history, deployment epoch, audit chain and available encrypted sample evidence. It does not regenerate keys. Separate checks require the business day and control jobs to be closed. |
| Stop writers | Stops the controller runner first, then control web, app and mail worker, and checks that those writers are no longer running. The database, proxy and remote tunnel remain in place. |
| Preserve private files | Copies `.env` and regular files under `storage/private` into a unique `storage/private/upgrade-backups/<timestamp-id>/configuration` directory. Earlier backup directories are excluded to prevent recursive copies. The existing files are not overwritten. |
| Back up MySQL | Runs `mysqldump` inside the existing `mysql:8.4` database container using a temporary private defaults file. SQL stays in a private `/tmp` file until copied to the host. The copy must be nonempty, have the expected completion footer and match the container's SHA-256 checksum before migration can proceed. |
| Apply the update | Runs the forward migration, `prepare-cafe`, and `audit-check`. Migration 008 adds tables for receiving metadata, supplier-name keys, supplier receipt images and repeat-safe catalog setup; migration files 001–007 remain unchanged. |
| Restart the saved services | Recreates only app, mail and enabled control services from the new images, waits for readiness, then starts the controller runner after the app is healthy. `--no-deps` prevents replacement of the database, proxy or remote-tunnel namespace owner. |

The new receiving image data is stored in the database. Full database dumps therefore include already-uploaded supplier receipt images and their history. Ordinary list APIs retrieve only image metadata. The pre-upgrade dump contains the database exactly as it existed before this run, so newly uploaded images after the upgrade belong in the next backup.

### Menu preparation and existing data

`prepare-cafe` installs the supplied café catalog automatically and records a repeat-safe setup marker. Existing reviewed imports and later owner edits are preserved on replay. The base supplied catalog contains 91 variants and 19 flavors. The prior authorized classroom installation can additionally receive its 3 assumed pitcher variants and 6 ingredient records at **zero stock**, provided its exact eligibility checks pass. No receiving quantity is invented.

Only the exact, untouched original examples and the exact synthetic employee promotion qualify for retirement; their database records remain. Existing custom names, prices, quantities, recipes, transactions and audit history are retained. A same-name custom item can therefore coexist with a newly supplied menu variant. Review the resulting menu and resolve any owner-specific naming or recipe conflict through the menu editor.

If optional classroom defaults return `review_needed`, the supplied base catalog remains installed and the conflicting optional assumptions are skipped. Read the command's summary and review the affected recipe or portion settings. A source-definition hash mismatch is an error requiring investigation; the updater does not silently replace a different previously installed definition.

## Verify the result

Open the **same address** you used before. The updater prints that saved URL; it does not choose a new IP, change the origin, re-enroll browsers or reconfigure the Tailscale public route. Refresh the browser fully to load the new assets.

Check the Payment summary settings purpose note for the owner-confirmed non-VAT status. Review a past transaction to confirm its saved details remain unchanged, then make a controlled new transaction and verify its summary/report classification. Check the supplied menu and applicable subcategories and open Inventory receiving history. For a controlled test, receive a small clearly identified test stock quantity with an optional receipt photo, then review its saved entry as the owner. Record an appropriate audited correction if that test should not remain in stock; do not delete ledger rows.

The mail worker resumes with the existing `storage/private/worker.env`. No new Gmail App Password is needed merely because of the upgrade. Mail configuration preservation does not prove delivery: if email acceptance is required, separately issue a controlled invitation or reset and verify the recipient's actual inbox. No Gmail delivery is claimed by this update.

If controls show stopped or uncertain admissions, review `/control` and use the authenticated **Start POS** action after checking the reported state. A healthy container does not automatically override a deliberately closed admission state. Test the same URL on the phone/tablet and, for the remote profile, from a different internet connection.

## Private backup contents and limits

Each successful backup directory contains:

- `database.sql`: the full application database dump, including encrypted application records and any receipt-image table already present.
- `database.sha256`: the digest produced inside the database container.
- `configuration/`: byte-for-byte copies of `.env` and the saved private files, including existing Gmail and application keys.
- `manifest.json`: copied-file digests and the selected profile.
- `BACKUP_VERIFIED.json`: verified dump size, digest and file-copy evidence.
- `UPGRADE_COMPLETED.json`: written only after migration, catalog preparation, audit verification and service startup succeed.

This local upgrade snapshot contains plaintext credentials and database contents. Keep it private and copy it to protected off-device storage. It is separate from the existing encrypted backup tooling. The updater does not export the MySQL server's user/grant database, Caddy private CA, runtime sessions, file-mail sink or Tailscale state volume. Those original Docker volumes and accounts are preserved in place. A complete disaster-recovery plan also protects those required assets and the appropriate software versions.

Hash and footer checks prove that the produced dump was copied intact; they do not prove that it can restore successfully on your target host. **A restore drill on a separate disposable MySQL instance remains required.** Verify restored row counts, audit verification, sample encrypted records, supplier images, keys and normal login behavior there before relying on the backup for recovery. Do not import a dump over the working café database as a casual test.

## If an update stops

The updater retains private snapshots and does not restore or erase anything automatically. Once downtime has begun, it attempts to leave app, mail and control writers stopped. If Docker itself is unavailable, it explicitly says shutdown could not be confirmed; inspect Docker before restarting anything.

| Failure phase | Next step |
|---|---|
| Build or initial read-only check | Existing services were not stopped. Correct the reported problem and rerun the updater. Missing/mismatched keys or migration checksums must be resolved using the preserved original files. |
| Backup or final pre-migration check | No migration command has run. Keep the retained files. Fix the problem and rerun. If you must reopen the old application first, use Docker Desktop to start the **existing old containers**, runner last, without recreating or rebuilding them. Do not use `up` against the newly built images while migration 008 is still pending. |
| Migration, catalog preparation or audit check | Keep writers stopped and retain the first pre-migration backup. MySQL DDL may have partially committed, so do not claim an automatic rollback or start old source against an unknown schema state. Resolve the reported cause and rerun the same updater; additive migrations and catalog setup are designed to resume safely. Escalate an integrity or checksum error for investigation. |
| Updated service startup | Keep the backup and inspect the app's container logs locally. Correct the startup problem and rerun the updater. It stops any writers that started during a partial startup failure. |

A hard power loss can leave `storage/private/upgrade.lock`. Confirm that no updater or migration is still running, inspect the retained backup and failure phase, then remove only that empty lock directory before retrying. Never delete `storage/private`, backups or database volumes to clear an update error.

## Verification evidence for these helpers

`tests/upgrade-system.py` executes the actual shell and PowerShell launchers using a fake Docker adapter and the actual PHP private-file/profile/snapshot helper. It checks operation order, LAN/remote/control selection, byte-preserving SQL transfer, unchanged private settings, refusal of wrong volumes and changed keys, and failures before and after the backup. The dump wrapper is executed with a mock `mysqldump` to check private credential-file handling and byte output. `tests/inventory-v060.php` separately exercises the receiving and image service on native PHP/PDO SQLite.

These are bounded source and orchestration tests. They do not constitute an actual Docker image build, Windows PowerShell 5.1/NTFS test, native MySQL dump/restore drill, physical-device test, remote-internet check or SMTP delivery test. Complete those checks on the intended laptop before the defense or shop deployment.
