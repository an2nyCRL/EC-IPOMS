# Safe in-place upgrade to EC-IPOMS v0.4.0

This procedure updates an existing EC-IPOMS installation, including a populated v0.3.0 database. Keep the existing business database, installation-specific secrets, employee identities, owner custody, and storage. Stage and review the new source, take a verified backup, then run the forward migration during a maintenance window. The source package is not a replacement database.

The upgrade does not require fresh owner bootstrap, a demonstration seed, or new encryption keys. Do not run `keys`, `seed-demo`, `bootstrap-invite`, a schema reset, a database/volume deletion, or the initial SQL file over the installed database. Do not use `docker compose down -v`. The generated `sql` output is installation reference material; the supported upgrade is the migration runner, which verifies migration history and records the one-time access change.

## 1. Record the existing installation and rollback set

Before changing files, record the live project path, exact source version, PHP executable and `php.ini`, web service identity, database name/host, private application configuration path, and the separate worker/backup/migration configuration paths. Verify the intended database privately; a correct credential for the wrong database is still the wrong target.

Before entering maintenance, have both established Business Owner custodians sign in to the existing installation with their own passwords and hardware keys. Confirm that these are active protected owner accounts, not merely accounts carrying the legacy administrator role. This is a concrete management-access check: v0.4.0 intentionally gives a non-owner administrator only Lead Operator authority. If there are no established owners, as can occur in an old demonstration database, or the owners cannot authenticate, preserve the data, source and private files and resolve owner custody before activating the new profile policy. Use the existing supervised custody review and owner-assisted recovery where its eligibility requirements can be satisfied. This release supplies no ownership-reset shortcut when the required owner evidence or approvals are unavailable; that case requires separate business custody resolution and a reviewed recovery procedure. Do not silently promote an administrator, reseed/reset the database, or treat a fresh demo or fresh bootstrap as an upgrade for an existing dataset.

Retain a matched backup set outside the live source directory and outside `public/`:

| Component | What to preserve |
|---|---|
| Business database | A transaction-consistent dump or approved database backup, including all business tables, `system_state`, `schema_migrations`, authentication/PIN data, outbox, and audit history. |
| Installed source | The full previous release, any reviewed local customizations, dependency manifest/lockfile, and the installed dependency set needed to run that release. |
| Application configuration | The actual `.env` or external file selected by `ECIPOMS_CONFIG`, including `TOKEN_PEPPER`, `ENCRYPTION_KEY`, `AUDIT_KEY`, `OUTBOX_PUBLIC_KEY`, `BACKUP_PUBLIC_KEY` if configured, and `DEPLOYMENT_EPOCH`. Do not replace this file with `.env.example`. |
| Separate private files | Existing worker configuration and its `OUTBOX_PRIVATE_KEY`, SMTP credentials, owner-only backup decryption keys, migration/backup connection files, audit archive configuration and independent ownership evidence. Keep their existing separation of custody. |
| Persistent storage | The complete existing `storage/` tree and any externally configured backup/archive/log paths. Preserve permissions as well as files. |
| Host configuration | Existing PHP runtime/extensions/trust store, HTTPS certificate, web configuration, scheduled task/service definitions, and file/database grants. Keep `APP_ORIGIN`, `WEBAUTHN_RP_ID`, and the reviewed owner hardware model configuration unchanged for this upgrade. |

Record hashes and backup completion privately. A file existing on disk is not proof that its contents can be restored. Verify decryption/authenticity when encrypted backups are used, then restore a selected backup into a separate, isolated target and compare staff counts, stock balances, representative paid orders/invoices, business-day totals, migration metadata, and audit head. Do not connect that restoration to the live worker or allow it to send messages.

The existing `backup` command can create an encrypted dump when a compatible MySQL client, a separate dump principal, a configured backup public key, and owner-controlled private key custody are already in place. Use the established backup process if those prerequisites are not available; do not improvise a key replacement. `backup-extract` authenticates and extracts into a new private directory. It does not import SQL or activate a restored installation. See [OPERATIONS.md](OPERATIONS.md) for the command contracts and the separate incident-recovery procedure. The extracted manifest contains secrets and must remain private.

## 2. Enter maintenance and stop background writes

Finish or record current cashier work, preserve any unsaved carts that the business needs, and prevent new transactions. Use the existing web server/site maintenance mechanism or stop the EC-IPOMS web process after active requests have drained. This release does not invent an application maintenance-mode setting. Keep MySQL running for the backup, checks, and migration.

Disable the mail schedule and any `expire`, archive, or other application-writing jobs. Allow an already-running bounded worker batch to finish before taking the final matched backup. Disabling a trigger alone does not finish its active process. Do not leave an older release serving requests against the database while the migration runs.

On a Windows installation using the supplied task name, an administrator can disable future starts with:

```powershell
Disable-ScheduledTask -TaskName 'EC-IPOMS Mail Worker'
Get-ScheduledTaskInfo -TaskName 'EC-IPOMS Mail Worker'
```

Use the installation's actual task name if different, and verify the task is no longer running. For an existing systemd installation, disable/stop the mail timer and wait for the current service batch to finish. Remove or pause an existing cron entry instead if that is the scheduler in use. These are alternatives; keep one active scheduler when service resumes.

With writes stopped, take and verify the final database/source/private-file backup set. Record the last committed business activity and audit checkpoint so later acceptance can compare against a known boundary.

## 3. Stage the reviewed source while preserving live data and configuration

Extract the v0.4.0 ZIP to a staging directory first. Compare it with the installed source and account for local customizations. Apply the reviewed source changes to the existing installation during maintenance. Preserve the actual `.env`, external private configuration files, complete `storage/`, database data directory or persistent Docker volume, and host/runtime settings. The shipped example configuration files are field references, not replacements for private values.

Keep the existing supported PHP runtime when it meets the release requirements; EC-IPOMS requires PHP 8.4 or newer and the extensions listed by `doctor`. If the host runtime must change, verify the candidate runtime separately and keep the former runtime available for rollback. A PHP executable bundled with another local server package may not meet these requirements. Update the installed Composer dependencies against the supplied reviewed `composer.lock` using `composer install`; do not run `composer update` as an unreviewed part of this upgrade. Keep the web document root restricted to `public/`.

The initial `database/schema.php`, `database/001_initial.mysql.sql`, and both `002_pos_access` schema files are preserved from the supplied v0.3.0 release. Existing migration checksums must match. Do not edit an old migration or its recorded checksum to make a failed upgrade pass.

## 4. Run the read-only upgrade check

Use the **preserved application configuration** for cryptographic settings and the **separate migration configuration** for the database connection. The migration principal must connect to the same installed database. It needs the read/write/DDL privileges required for the upgrade; those privileges must not be given to the ordinary web runtime or mail worker. `config/migration.example.env` shows the connection fields. It does not contain application encryption keys.

Example for Windows PowerShell; replace these paths with the recorded existing paths:

```powershell
$ProjectPath = 'C:\EC-IPOMS'
$PhpPath = 'C:\PHP84\php.exe'
$AppConfig = 'C:\ECIPOMS-private\app.env'
$MigrationConfig = 'C:\ECIPOMS-private\migration.env'

Set-Location -LiteralPath $ProjectPath
& $PhpPath bin/console.php upgrade-check "--config=$AppConfig" "--db-config=$MigrationConfig"
if ($LASTEXITCODE -ne 0) { throw 'Upgrade check failed. Preserve the installation and resolve the reported mismatch.' }
```

If the actual application configuration is the preserved project `.env`, set `$AppConfig` to that existing file. Do not move private files merely to match the example. A Unix/manual equivalent is:

```sh
php bin/console.php upgrade-check --config=/private/existing-app.env --db-config=/private/migration.env
```

`upgrade-check` performs reads only and refuses an empty or uninstalled target. It reports the installed and pending migration IDs and verifies:

- The four required application keys have valid 32-byte encodings and the deployment epoch is present.
- The installed `system_state.epoch` matches the preserved configuration before any migration DDL or row mutation.
- All recorded migrations are recognized by this release, their checksums match, and tables recorded by applied migrations exist.
- The existing audit chain and its head verify using `AUDIT_KEY`.
- When available, one preserved encrypted authenticator record and one encrypted discount-proof record can be opened with `ENCRYPTION_KEY`, without printing their contents.

For an ordinary v0.3.0 installation, `installation` is `existing`, `pending_migrations` contains `003_small_cafe`, and `one_time_access_reset_pending` is `true`. An earlier tracked installation may also require `002_pos_access`. A completed v0.4.0 installation reports no pending migrations and no pending access reset.

This check cannot establish every historical key match from application configuration alone. Legacy rows do not contain universal key fingerprints. Preserve `TOKEN_PEPPER` and the original outbox/backup keypairs from the verified backup set. An empty audit chain cannot prove audit-key continuity, and no available ciphertext means encryption-key continuity is unproven; the output labels these cases explicitly. `mail-check` separately checks the configured worker keypair and epoch. None of these commands proves SMTP delivery, restoration, operating-system permissions, or the correctness of a backup set.

If the command reports an epoch, key, checksum, table, or audit mismatch, stop before migration. Restore the correct private configuration or investigate the discrepancy. Do not generate keys, change `system_state.epoch`, remove migration history, or repair the audit head merely to bypass the failure.

## 5. Apply the forward migration and required grants

After the successful preflight and verified backup, with maintenance still active:

```powershell
& $PhpPath bin/console.php migrate "--config=$AppConfig" "--db-config=$MigrationConfig"
if ($LASTEXITCODE -ne 0) { throw 'Migration did not complete. Keep maintenance active and inspect the reported error.' }

& $PhpPath bin/console.php upgrade-check "--config=$AppConfig" "--db-config=$MigrationConfig"
if ($LASTEXITCODE -ne 0) { throw 'Post-migration verification failed.' }
```

`migrate` invokes the same preflight itself before even `CREATE TABLE IF NOT EXISTS`. Running the preflight separately makes its result reviewable; it is not the only place the guard runs.

### Exact v0.4.0 database changes

| Change | Effect |
|---|---|
| New `inventory_counts` table | Adds immutable physical-count observations, inventory version, expected/count/variance quantities, employee attribution, time, notes, and a unique retry key. An observation does not rewrite stock or its movement ledger. Stock corrections remain separately protected owner actions. |
| New `003_small_cafe` history row | Records the checksum and completion of this forward migration. Initial and 002 metadata remain unchanged. |
| Existing authentication sessions | Every currently unrevoked authentication session is revoked once as the profile policy changes. Rows remain for history. Employees and owners sign in again. |
| Existing pending approval requests | Requests with `status='pending'` are changed to `cancelled` once. The requests and their evidence remain; review and submit still-needed requests under the new policy. |
| Existing business and identity data | Staff IDs, stored role IDs, passwords, personal PIN verifiers, terminal enrollment, owner keys, audit history, inventory, orders, payments, invoice snapshots, and other business records are retained. |

The effective profiles are now Business Owner for an account with the existing `is_owner=1` flag and Lead Operator for every other employee. Old cashier, kitchen, lead, and non-owner administrator role IDs remain stored for historical continuity. A legacy non-owner administrator does not acquire owner authority. Owners retain password-plus-hardware authentication; ordinary employees can use their existing password and their individual PIN on an enrolled terminal. New employees accept an owner-approved email invitation with email proof, their own password, and a six-digit personal PIN. Attendance remains excluded.

MySQL DDL is not treated as if it can be rolled back with a transaction. A failed migration may leave its additive table or a `started` marker. After correcting the actual cause, the same source and matched private configuration can resume it. The final session revocation, pending-request cancellation, and `003` applied marker commit together. Once `003` is applied, rerunning `migrate` does not revoke new sessions or cancel new requests. Do not delete its marker to force a rerun.

Use the database administrator/migration principal to review the v0.4.0 additions in `deployment/privileges.example.sql` against the installation's actual principals/schema. The app needs read/insert access to count observations, while count updates/deletes remain prohibited by the sample grants. The mail worker needs its restricted `SELECT (id, epoch)` access to `system_state` in addition to its existing outbox/challenge grants. Preserve the separation between app, mail, backup, and migration identities; never copy a sample password or grant production root access to the app. Verify the resulting grants on the target host.

## 6. Verify before reopening, then resume the worker

Run configuration and integrity checks with the appropriate runtime configuration, without exposing private contents:

```powershell
& $PhpPath bin/console.php doctor "--config=$AppConfig"
& $PhpPath bin/console.php audit-check "--config=$AppConfig"
& $PhpPath bin/console.php mail-check '--worker=C:\ECIPOMS-private\worker.env'
& $PhpPath bin/console.php mail-status '--worker=C:\ECIPOMS-private\worker.env'
```

Inspect each exit status and output separately. Do not treat a later successful command as evidence an earlier failure passed. Update only required fields in the existing worker file, retaining its original outbox keypair and matching epoch; see [MAIL_SETUP.md](MAIL_SETUP.md). `mail-check` opens no SMTP connection and sends no messages. `mail-status` reports queue counts. Resuming the schedule can send due queued messages.

Before normal customer work, compare the preserved records and totals at the maintenance boundary. Confirm that both existing owners can sign in with their real hardware keys at the unchanged origin, an employee's existing password/PIN works, the old browser sessions have ended, and legacy non-owner admin access is operational only. Verify representative invoice reprints and stock reconciliation. Review the cancellation of pending approval requests and deliberately resubmit any still-needed business action. Use the isolated acceptance environment for write-path rehearsals; do not add fictional transactions to the production ledger.

For an existing Windows task whose executable, project, configuration, and log paths remain correct, re-enable the recorded task after these checks:

```powershell
Enable-ScheduledTask -TaskName 'EC-IPOMS Mail Worker'
Get-ScheduledTaskInfo -TaskName 'EC-IPOMS Mail Worker'
```

If the task action needs updating, inspect it first and use the supplied installer with `-Replace` only for that deliberate update. The installer does not supply credentials or alter script execution policy. Recheck the actual service account's file access. Resume other reviewed background jobs, reopen the site, and monitor the first operational period. Complete a business-authorized invitation/code delivery test and verify schedule restart after reboot as deployment checks; transport acceptance alone does not establish inbox delivery.

## 7. Roll back as a matched set if necessary

Keep maintenance active and stop all application/worker writers. Preserve the failed candidate and its diagnostic evidence. Restore the **matched pre-upgrade database, previous source/dependencies, original application/private key files, persistent storage, and host configuration** using the verified rollback procedure. Do not try to reverse this upgrade by dropping `inventory_counts`, deleting migration rows, or overwriting individual role/session records. That would neither restore the original session/approval state nor reconcile later business activity.

If no business writes occurred after the maintenance backup, the recorded snapshot is the rollback boundary. If operations resumed, preserve and reconcile every subsequent payment, invoice, inventory movement, mail outcome, and security change before deciding a recovery point. Never silently discard those events by importing an older dump. A restored snapshot can contain older sessions or approvals; keep it isolated until controlled recovery has invalidated stale access and reviewed post-backup revocations. Incident recovery, including a deliberate epoch change, is a separately reviewed operation described in `OPERATIONS.md`; an ordinary forward upgrade must retain the current epoch.

## Verification supplied with this release

`tests/upgrade-preflight.php` exercises actual PHP migration/preflight code and CLI subprocesses using isolated synthetic SQLite databases. Its mutation-denying driver fails any attempted DDL or data mutation during the read-only checks and rejection paths. The nine cases cover wrong/missing config, epoch mismatch, changed audit/encryption keys, altered audit head, checksum/future-version/table failures, interrupted 003 resumption, safe rerun, honest absent-key-evidence reporting, separate app/DB configs, and refusal of empty upgrade targets. Results: `tests/upgrade-preflight-results.json`.

The separate native MySQL test uses the original v0.3.0 installer and populated synthetic records, then applies this source's forward migration and compares all 52 prior application tables plus migration metadata. It covers a rejected wrong-epoch upgrade, preserved data, one-time invalidation, rerun, restricted runtime/worker principals, and selected independent-process transaction cases. See [MYSQL_TESTING.md](MYSQL_TESTING.md) and `tests/mysql-results.json` for its exact server, counts, and limits.

These results do not claim that a real café backup was restored, a Windows host was upgraded, Gmail delivered mail, an actual scheduled task survived reboot, or real owner hardware was exercised. Record those remaining checks on the deployment where they are actually performed.
