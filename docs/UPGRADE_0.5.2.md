# Preserve the existing installation while upgrading to v0.5.2

> Historical v0.5.2 procedure. For the current v0.6.2 release, use the current safe upgrade guide. POS Controls have been removed; do not run the old control setup commands below. Database migration 007 and its historical data remain retained.
The v0.5.1-to-v0.5.2 upgrade adds the optional tablet service controls to the same EC-IPOMS project and database. Apply additive migration `007_service_control` before starting the new application release. Enabling the controls is a separate host-console setup; migration alone does not start Docker operations or change an employee's privileges.

For the earlier backup, owner-custody, storage-transfer and migration-account procedure, retain [UPGRADE_0.5.1.md](UPGRADE_0.5.1.md). Use this guide for the current version and pending-migration expectations. For phone/tablet HTTPS setup, use [DEPLOYMENT_LAN.md](DEPLOYMENT_LAN.md); the optional controls installation follows [TABLET_CONTROLS.md](TABLET_CONTROLS.md).

## What is preserved and what is added

Migration 007 adds only `service_control_jobs`, `service_control_state` and `service_control_events`: 38 columns and four foreign keys. The resulting schema has **71 application tables, 628 columns and 118 foreign keys**, plus `schema_migrations`. Original migration definitions 001–006 are unchanged. A first controller observation or command initializes the new singleton state; migration does not insert or rewrite business data.

Retain the original staff records, passwords/PIN verifiers, owner factors, access versions, sessions, invitations, pending approvals, orders, payments, inventory movements, named diners and timers, receipt snapshots, audit chain, Gmail worker configuration, keys and deployment epoch. No catalog import, sample setup, stock receipt or serial reset is part of 007. Attendance remains excluded.

The native MySQL 8.4.13 test installed the untouched delivered v0.5.1 source separately, populated synthetic ordinary sales, invoices, PIN sessions, a named Unli diner and refill identity history, and compared every row in all 68 original tables and all six old migration markers immediately after upgrade. It found no original-row changes. This is reproducible test evidence in `tests/mysql-v052-results.json`; it does not establish that a particular café backup or Docker host has already been upgraded.

## 1. Record and back up the actual installation

Record the existing release, Compose project, database container/network, actual MySQL volume, private application and worker profiles, and any reviewed local changes. For an existing LAN stack:

```sh
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml ps
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml config --volumes
```

Inspect the recorded database container's network and mounts locally. Use its actual name in place of `EXISTING_DATABASE_CONTAINER`:

```sh
docker inspect --format '{{.Name}} {{json .NetworkSettings.Networks}} {{json .Mounts}}' EXISTING_DATABASE_CONTAINER
```

Preserve a verified matched rollback set: a consistent database backup; old source/dependencies/runtime; application keys and epoch; separate mail/backup/migration custody files; storage; HTTPS trust material; existing service definitions; and the exact database volume/project identity. Verify restoration on an isolated target with outbound mail disabled. A different Compose project can select a different empty volume even when the logical YAML volume name looks identical.

Do not run `keys`, `seed-demo`, `seed-demo-owner`, a fresh bootstrap, a database reset, `down -v`, or volume pruning against the installed database. Do not replace its configuration with an example file or alter migration checksums to force a match. Existing real owner accounts keep their hardware authentication; a teaching owner is still explicitly a demonstration identity.

## 2. Stop writes and stage the new source

Finish current service and close the business day where practical. Use the established maintenance procedure to prevent new web requests, drain active operations and stop scheduled mail/expiry/export writers. Keep MySQL running. Take the final matched backup after writes stop. There is no new maintenance flag and no browser control that performs this release upgrade.

Stage this release in the existing project location after reviewing local changes. Preserve private files and storage. Build a one-off tools image from the staged source:

```sh
docker build -f Dockerfile.lan -t ec-ipoms:0.5.2-tools .
```

The image installs the supplied Composer lock; it does not copy private configuration into the image. On a manual installation, use the supported PHP 8.4 runtime and `composer install --no-dev --no-interaction --prefer-dist`. Retain the old release for rollback.

## 3. Preflight, migrate, then verify again

Use the preserved application profile for the keys/epoch and a separate private migration database profile for schema authority. The migration profile contains only `DB_DSN`, `DB_USER` and `DB_PASSWORD` for the same installed database. The web app and service runner must not receive this migration account. `config/migration.example.env` shows the file structure without providing a usable password.

### Docker on macOS/Linux

Set these three paths/names to recorded values. The database DSN inside the migration file must resolve the existing database from the chosen network. The path examples are placeholders, not new credentials.

```sh
EcipomsNetwork='EXISTING_DATABASE_NETWORK'
EcipomsAppConfig='/absolute/private/existing-app-or-lan-app.env'
EcipomsMigrationConfig='/absolute/private/migration.env'

docker run --rm --user "$(id -u):$(id -g)" --network "$EcipomsNetwork" --entrypoint php \
  --mount "type=bind,src=$EcipomsAppConfig,dst=/run/ecipoms/upgrade-app.env,readonly" \
  --mount "type=bind,src=$EcipomsMigrationConfig,dst=/run/ecipoms/migration.env,readonly" \
  ec-ipoms:0.5.2-tools bin/console.php upgrade-check \
  --config=/run/ecipoms/upgrade-app.env --db-config=/run/ecipoms/migration.env
```

Inspect the result and exit status. For v0.5.1 the only pending migration must be `007_service_control`. Repeat the same command with `migrate` in place of `upgrade-check`, inspect its result, then repeat `upgrade-check` and require an empty pending list. Run each step separately; do not continue after an error. These temporary mounts are read-only and disappear with the one-off container. No new database container or volume is created by this procedure.

### Docker on Windows PowerShell

Use the Docker Desktop Linux-container engine and the actual absolute Windows paths:

```powershell
$EcipomsNetwork = 'EXISTING_DATABASE_NETWORK'
$EcipomsAppConfig = 'C:\ECIPOMS-private\existing-app-or-lan-app.env'
$EcipomsMigrationConfig = 'C:\ECIPOMS-private\migration.env'
$EcipomsMigrationArgs = @(
  'run', '--rm', '--network', $EcipomsNetwork, '--entrypoint', 'php',
  '--mount', "type=bind,src=$EcipomsAppConfig,dst=/run/ecipoms/upgrade-app.env,readonly",
  '--mount', "type=bind,src=$EcipomsMigrationConfig,dst=/run/ecipoms/migration.env,readonly",
  'ec-ipoms:0.5.2-tools', 'bin/console.php'
)
docker @EcipomsMigrationArgs upgrade-check --config=/run/ecipoms/upgrade-app.env --db-config=/run/ecipoms/migration.env
if ($LASTEXITCODE -ne 0) { throw 'Preflight failed; keep maintenance active.' }
```

After reviewing the pending list, run the same last two lines with `migrate`, then again with `upgrade-check`. Check `$LASTEXITCODE` after each call. PowerShell execution and Docker Desktop file permissions remain target-machine checks; do not translate the Unix `id` substitution into an invented Windows user ID.

### Manual PHP installation

The implemented command contracts are:

```sh
php bin/console.php upgrade-check --config=/private/existing-app.env --db-config=/private/migration.env
php bin/console.php migrate --config=/private/existing-app.env --db-config=/private/migration.env
php bin/console.php upgrade-check --config=/private/existing-app.env --db-config=/private/migration.env
```

If coming directly from v0.5.0, the expected pending list is 006 and 007. From v0.4.0 it is 004–007. Review the earlier release's upgrade procedure for its additional tables and runtime grants. The new upgrade does not repeat the original 003 access reset when that migration is already applied.

Preflight checks the existing epoch, migration order/checksums, schema presence, audit chain and available authenticated-decryption samples. A mismatch requires the correct preserved configuration or an integrity investigation. Do not generate replacement keys, rewrite `system_state` or repair audit hashes merely to pass preflight.

MySQL DDL is not transactionally rolled back. If a forward migration leaves a `started` marker, retain the error, fix its cause and resume the same reviewed migration. Do not remove the marker or drop additive tables as an improvised retry. Repeated successful migration is a no-op.

## 4. Choose whether to enable the optional controls

A normal existing application with controls disabled continues to accept operations after upgrade. The original runtime's schema-wide SELECT grant covers reading the new state table; no runner account or Docker socket is needed until the feature is enabled. A custom runtime grant policy must permit that SELECT explicitly.

To add tablet Start/Stop/Restart, follow [TABLET_CONTROLS.md](TABLET_CONTROLS.md). It uses the original private LAN profile, generates a separate restricted runner account locally, applies reviewed grants through the authorized database administrator, and enables `compose.controls.yaml`. Keep `compose.lan.yaml` as the base; do not merge the development `compose.yaml` or an old port override into the LAN stack.

Once the reviewed controls are enabled, the helper includes the overlay automatically:

```sh
./start-lan.sh --build
./start-lan.sh --status
```

PowerShell uses `.\start-lan.ps1 -Build` and `.\start-lan.ps1 -Status`. This host action rebuilds the reviewed release. The tablet's Restart button only restarts the existing app container; it does not deploy a new image or run migrations.

## 5. Acceptance and recovery

Before reopening, verify the original account/PIN sign-in, a representative retained invoice, inventory movement reconciliation, named diner clocks and audit chain. Run `doctor` and `audit-check` using the actual application profile. Check the preserved mail worker configuration separately; `mail-check` does not connect to SMTP or prove delivery. Do not produce fabricated sales in a live ledger to demonstrate the upgrade.

When controls are enabled, complete the target checklist in TABLET_CONTROLS: trusted Android access; one existing labeled app container; stop/restart blockers; actual Docker stop/start/health; receipt-link download while app is stopped; and database/worker/control persistence. The host, Docker, router and database must remain on throughout.

If deployment fails before business writes resume, keep the system in maintenance and restore the matched backup/source/configuration only under the recorded rollback plan. If later writes occurred, preserve them and reconcile before any restore; blindly restoring an older database would discard them. Deleting the optional enable marker while admission is closed is not a recovery command and will not reopen service. Use the authenticated Start path or the documented host investigation in TABLET_CONTROLS.

**Executed evidence:** lifecycle modules 35/35; fixed Docker HTTP protocol against a test-only loopback server 28/28; native MySQL upgrade/privilege/concurrency cases 22/22. Actual Docker daemon lifecycle, Unix socket permissions, host reboot, PowerShell execution, café Android certificate/download behavior, real Gmail delivery and live fiscal registration remain deployment checks. See the corresponding JSON files in `tests/` and the current `TESTING.md` evidence index.
