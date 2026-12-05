# Update an existing installation to v0.6.2

Use **EC-IPOMS_v0.6.2_Complete.zip**. It is the full existing source project and also serves as the update overlay. There is no second partial ZIP to choose. It contains `deploy/fresh/bootstrap.yaml`; do not copy only the obviously changed PHP/JS files.

## What is preserved

The automatic updater supports the completed clean installation named `ec-ipoms-clean-demo`, with migration 007 or later. It keeps the existing project name, `ec-ipoms-clean-demo_ec_ipoms_mysql` volume, accounts/password/PIN verifiers, orders/payments, issued copies, stock history, named diners, private application/worker keys, Gmail settings, saved HTTPS origin and remote tunnel identity. It does not seed/reset the database or generate replacement credentials.

Migration 009 adds three tables. Proposed ingredient/packaging definitions begin at zero and record no delivery. Existing legacy stock is not converted or erased. Historical recipe mappings and service-control records remain stored. New operations use manual inventory; POS Controls is retired.

## 1. Prepare the running installation

Finish/cancel pending orders, finish kitchen/refill work, review leftovers, collect outstanding assessments, release each dining group and close the business day. Expired timers alone are not checkout. Pause other operators and private configuration edits during the update.

Keep the hosting laptop, Docker Desktop and the existing database container running. Retain the existing `.env` and the entire `storage` folder. Save a private copy of the old application folder before replacing source. Do not share that private copy: it contains account and mail configuration.

The updater will create an additional database/configuration snapshot before migration. Copy it to protected off-device storage afterwards; a verified file copy is not a tested restoration.

## 2. Merge the full source

Extract the ZIP to a temporary directory. Open its `EC-IPOMS` folder and merge **all its contents** into your existing project folder, replacing matching source files and merging subfolders. This includes `app`, `public`, `views`, `database`, `deploy`, scripts, Composer files and documentation.

Preserve local files absent from the ZIP. In particular, keep `.env`, `storage`, installed private settings, saved URL/tunnel data and dependencies. Do not delete the existing project directory, do not replace its entire `storage` folder, and do not create `EC-IPOMS/EC-IPOMS` nesting.

On macOS, a folder merge can be performed with `ditto` after choosing the real source and target paths:

```sh
ditto "/path/to/extracted/EC-IPOMS" "/path/to/current/EC-IPOMS"
```

On Windows, copy the contents of the extracted folder into the existing folder and choose replacement for matching source files. A full-folder backup remains useful if you have local source customizations.

From the existing project directory, confirm that `deploy/fresh/bootstrap.yaml`, `upgrade-system.sh` and `upgrade-system.ps1` are present. The archive intentionally contains no `.env`, `storage`, database, real password or Gmail App Password.

## 3. Check, then apply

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

Check mode builds new images and runs read-only installation/database checks. It does not stop existing services, change restart policies, migrate, prepare data or replace private files.

Apply mode performs these operations in order:

1. Verify the original private profiles, preserved project/volume and matching database container.
2. Build setup/app/mail images while current services remain available.
3. Run migration preflight and confirm completed business work.
4. Find only the old `control-runner` and `control-web` containers with the exact saved project/service labels, verify those identities, set their restart policy to `no`, and stop the runner before the web service. No unrelated container or volume is removed.
5. Stop app/mail writers and confirm they are stopped; recheck operational completion.
6. Save original private files under `storage/private/upgrade-backups/<run>/configuration`.
7. Generate a SQL dump of the existing bundled database, transfer it as bytes, and verify nonempty content, completion footer and SHA-256. Private configuration must still match the snapshot.
8. Recheck migration preflight, apply pending additive migrations through 009, run repeat-safe `prepare-cafe`, and verify the audit chain.
9. Recreate app and mail worker, then recreate the proxy to load routing that no longer targets POS Controls. The database and tunnel/state volumes remain.
10. Record completion beside the private backup and print the same saved access address.

Old control profiles/markers remain private historical evidence. New launchers ignore them; the app does not use their saved stopped/accepting flag. An old queued control job is retained as history and is not executed. Old control entry points are overwritten with retirement notices, so merging does not leave a functional obsolete feature behind.

## 4. Review the result

Open the existing HTTPS address and fully refresh or close/reopen the browser tab. Sign in normally. Check:

- POS Controls is absent; daily host startup is performed from the laptop.
- Your previous orders, employees, stock movements and saved copies still appear.
- Inventory shows proposed purchased items at zero, with no invented receiving entry. Existing used legacy examples keep their old unit/balance and are identified for review.
- Receive a real delivery or enter a reviewed count before using stock. Set a positive reorder threshold only where you want alerts.
- Record actual ingredient use/waste; a normal sale does not deduct a recipe.
- Mark menu availability manually; an optional reason helps the next operator.
- An ended served group still offers Record leftovers until release. Pay/review assessments before releasing the group and closing the day.
- Photo/history viewers show one Close action; editable forms have distinct Cancel and Save actions.

Review any `review_needed` result from preparation. Conflicting customized menu/billing data is preserved rather than overwritten. The user-relayed non-VAT confirmation remains as in v0.6.1; old financial snapshots are not relabeled.

## If something fails

| Failure stage | Expected state and next action |
|---|---|
| Missing source file / profile / volume; build or first check | No database migration has started. Merge the complete source into the correct existing folder, retain original private files, start the original database and resolve the reported prerequisite. |
| Control retirement or writer shutdown | No migration may begin until writers are confirmed stopped. Inspect the exact old control containers on the host. The script refuses a label mismatch instead of stopping another project. |
| Configuration snapshot, dump or verification | Original database is unchanged by migrations. Partial private snapshot is retained. Resolve access/disk/configuration consistency, then rerun; a new backup directory is used. |
| Migration or preparation | Writers remain stopped. Preserve the printed backup. Resolve the specific reported cause and rerun forward using the same source/profiles. Do not generate keys or import seed data. |
| Recreated app/mail/proxy fails health | Failure cleanup attempts to keep app/mail/control writers stopped; database/tunnel remain. Keep users out, inspect local logs and resolve the cause. Rerun the updater after review. |
| Stale upgrade lock | Confirm no upgrade is running and inspect the previous output/backup before removing only `storage/private/upgrade.lock`. It is an empty coordination directory, not the database. |

Never use `docker compose down -v`, volume deletion, a fresh installer or seed commands to resolve an upgrade error. Reverting source alone after a successful migration is not a safe rollback. A full rollback requires a reviewed restore of the matching SQL/configuration backup into an isolated target before any live switch.

## Everyday startup after the update

Turn on the hosting laptop, connect its café network, open Docker Desktop and use the saved start script. Keep it awake throughout service. The tablet opens the same address; it cannot boot the laptop. See [HOST_STARTUP.md](docs/HOST_STARTUP.md). The optional remote tunnel still requires the host's internet connection.

The upgrade does not test real Gmail delivery, remote access, actual phone downloads, owner hardware credentials or restoration on your laptop. See [VERIFICATION_v0.6.2.md](docs/VERIFICATION_v0.6.2.md) for what was exercised here and what must be checked at deployment.
