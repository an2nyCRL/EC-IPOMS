# Safe in-place upgrade to EC-IPOMS v0.5.1

This guide upgrades the existing project and business database. The normal v0.4.0-to-v0.5.1 path applies three additive migrations, retains every preexisting application row, and keeps the installation's original keys and deployment epoch. The supplied menu is a separate owner-reviewed import; migration does not replace or reseed the catalog.

Read [CATALOG_AND_INVENTORY.md](CATALOG_AND_INVENTORY.md) for the import and operating rules, [DEPLOYMENT_LAN.md](DEPLOYMENT_LAN.md) for the network transition, and [MYSQL_V051_TESTING.md](MYSQL_V051_TESTING.md) for the executed native-database evidence. Docker orchestration, actual café backup restoration, device trust and the installed production grants remain target-machine checks. A passing synthetic upgrade test is not a completed installation upgrade.

## What this revision adds

From v0.5.0, only `006_named_diners` is pending. It adds `dining_rosters`, `dining_diners` and `refill_diners`; the previous migration definitions are unchanged. The schema has 68 application tables, 590 declared columns and 114 foreign keys, plus migration history. There is no new access reset. Earlier in-progress groups retain the original group clock; the migration does not invent historical customer names. Newly paid Unli groups require one named slot per paid participant.

The native MySQL test starts from the untouched v0.5.0 source and preserves all 65 original tables and five migration records byte-for-byte immediately after migration. From a v0.4.0 installation, 004, 005 and 006 are applied in order. v0.5.0's separate historical 53-table preservation evidence remains labeled historical; it is not counted again as a current test.

Review the updated grant examples: the runtime needs access to the three new tables; `refill_diners` is append-only to it. The expiry principal needs the named timer/session tables, audit insertion and the audit-head update. The queue worker does not gain business-table access. Preserve account-specific production grants and test them before service resumes.

Loading the optional defense billing/menu samples is a separate, explicit owner action on the permitted synthetic teaching installation. Migration does not load samples, change real prices, receive stock, reset serials, touch Gmail credentials, or confer owner status. Digital receipt download replaces the receipt-printer demonstration requirement.

## 1. Preserve a matched installation and rollback set

Before maintenance, record the current release, project directory, PHP executable/configuration, database name and endpoint, web and worker service identities, private configuration paths, and all persistent storage. For Docker, record the actual Compose project name, database container, database network and mounted MySQL volume name. A matching logical volume key in a different Compose project can create a different empty physical volume.

Have both established Business Owners sign in with their own passwords and hardware keys at the current trusted origin. Confirm their protected owner status. A legacy non-owner administrator remains a Lead Operator; this upgrade does not confer ownership. If owner custody is missing or hardware sign-in fails, retain the installation and resolve custody through the existing supervised recovery/review process before reopening. A fresh demonstration database, owner seed or bootstrap is not recovery for populated business data.

For an existing synthetic teaching installation, verify its existing permitted demo accounts instead of treating hardware custody as already established. The optional teaching owner remains a demonstration identity; do not invent real-owner evidence or run real bootstrap over seeded staff. The same backup, key, epoch and data-preservation steps still apply to upgrading the teaching database.

Preserve and verify the following as one rollback set, outside `public/` and outside the live replacement directory:

| Component | Required retained material |
|---|---|
| Database | Consistent backup of the entire installed database, including business rows, credentials, `system_state`, `schema_migrations`, audit, mail outbox, pending work and original invoice snapshots. |
| Previous release | Full source, reviewed local changes, `composer.json`, `composer.lock`, installed dependencies, and the runtime needed to run it. |
| Application private configuration | The existing file selected by `--config`/`ECIPOMS_CONFIG`, or the existing project `.env`. Preserve `TOKEN_PEPPER`, `ENCRYPTION_KEY`, `AUDIT_KEY`, `OUTBOX_PUBLIC_KEY`, `DEPLOYMENT_EPOCH` and configured backup public key exactly. |
| Separate custody files | Original worker private key and SMTP configuration; backup decryption keys; migration/backup/archive connection files; owner recovery and hardware custody evidence. Keep their existing access separation. |
| Storage and host setup | Existing `storage/` and external storage/log/archive paths, permissions, service/task definitions, PHP configuration/extensions, HTTPS trust material, DNS and firewall settings. |
| Docker state, if used | Exact existing MySQL volume and Compose project identity; any runtime/mail volumes; Caddy data/config volumes if already used. Preserve the original host `storage/` when transitioning from a source bind mount. |

Verify a backup by restoring it into an isolated target and comparing identities, representative paid orders/invoices, stock/movement balances, business-day totals, migration metadata and audit head. Keep its worker disconnected from real delivery. Merely listing a dump file does not verify restoration. If using the existing encrypted `backup`/`backup-extract` commands, retain the established key custody and follow [OPERATIONS.md](OPERATIONS.md); extraction does not import SQL or activate a restored site.

Do not run `keys`, `seed-demo`, `seed-demo-owner`, fresh bootstrap commands, a database reset, or initial SQL against the installed database. Do not replace private configuration with an example file. Do not use `docker compose down -v`, volume deletion or pruning as an upgrade step. Do not change an old migration or its stored checksum to bypass a mismatch.

## 2. Enter maintenance and stage this release

Finish or record current customer work, prevent new requests, and drain the existing web process. Use the installation's web-server/service maintenance procedure; there is no invented `MAINTENANCE_MODE` application flag. Stop scheduled mail/expiry/export writes and allow active bounded jobs to finish. Keep the database available for backup, preflight and migration. Take the final verified matched backup after writes stop.

Extract the release into staging and review local customizations before replacing source. Preserve actual private files and storage. Use PHP **8.4 or later within major version 8**, its required extensions, and the supplied Composer lock. Install the reviewed dependencies with:

```sh
composer install --no-dev --no-interaction --prefer-dist
```

Run this with the intended PHP executable available to Composer. Do not substitute an unreviewed `composer update`. Keep the former source/runtime available for rollback. The web document root remains `public/`.

The original `database/schema.php`, `001_initial.mysql.sql`, `002_pos_access.php`/`.mysql.sql` and `003_small_cafe.php`/`.mysql.sql` remain unchanged. Compared with v0.4 it adds `004_cafe_catalog.php`/`.mysql.sql`, `005_billing_invoice.php`/`.mysql.sql` and `006_named_diners.php`/`.mysql.sql`. Compared with v0.5.0, only 006 is new; 004/005 are also byte-identical to that baseline. Generated `php bin/console.php sql` output is schema reference material, not the supported in-place migration procedure: it does not replace migration history and preflight checks.

## 3. Use separate database authority for migration

The preserved application configuration supplies the cryptographic settings. A separate private database-only file supplies the migration connection through `--db-config`. Its format is shown by `config/migration.example.env`: `DB_DSN`, `DB_USER` and `DB_PASSWORD`. Confirm privately that it targets the same installed database. A valid credential for a different database is still the wrong target.

Use a database administrator to grant the migration identity only the schema-scoped permissions required for the pending migrations, and revoke or disable its active use after the maintenance window. Do not give its configuration to Apache, the app container, the mail worker or browser users. Do not use the migration identity as the normal application connection.

For an already applied v0.4 database, the 004/005/006 runner reads installed data, creates the new tables, and inserts/updates `schema_migrations`. It needs schema reads, table-creation authority and migration-history writes. It does not need destructive `DROP`, global `FILE`, `GRANT OPTION` or runtime ownership of the server. An earlier installation still pending 001–003 also needs those earlier creation/index and controlled data-update operations; review its actual pending list. The repository does not create a migration account or invent a password.

| Identity | Upgrade responsibility |
|---|---|
| Migration/DB administrator | Apply pending 001–006 in order; review target schema and grant changes. Its private connection is used only by the maintenance process. |
| Application | Ordinary reads plus the table-specific mutations in `deployment/privileges.example.sql`; no DDL or writes to `schema_migrations`. Menu import serializes on `system_state`, not a migration-table write lock. |
| Mail worker | Restricted outbox reads/updates, challenge reads, `system_state(id,epoch)` reads and `staff(id,access_version)` reads; no password or financial writes. |
| Backup/archive/expiry identities | Keep their separate reviewed scopes; none becomes the application's migration connection. |

The privilege file is a reviewed starting point with placeholder schema/account/host names. Apply it to the actual principals through the owner's database administration process. Existing broader grants are not removed by adding narrower ones: inspect `SHOW GRANTS` for each actual account and reconcile excessive authority deliberately. Changing `MYSQL_USER`/`MYSQL_PASSWORD` environment values does not migrate an already initialized MySQL data volume or rewrite its existing users.

## 4. Run the read-only preflight, then migrate

All examples below are run from the staged project root in an execution environment that can reach the recorded existing database. Replace file paths with the preserved installation paths. Command options use `--name=value`. Keep credentials in their private files, not command arguments or shell history.

### Manual or Windows installation

PowerShell:

```powershell
$ProjectPath = 'C:\EC-IPOMS'
$PhpPath = 'C:\PHP84\php.exe'
$AppConfig = 'C:\ECIPOMS-private\existing-app.env'
$MigrationConfig = 'C:\ECIPOMS-private\migration.env'

Set-Location -LiteralPath $ProjectPath
& $PhpPath bin/console.php upgrade-check "--config=$AppConfig" "--db-config=$MigrationConfig"
if ($LASTEXITCODE -ne 0) { throw 'Preflight failed. Keep maintenance active and resolve the mismatch.' }

& $PhpPath bin/console.php migrate "--config=$AppConfig" "--db-config=$MigrationConfig"
if ($LASTEXITCODE -ne 0) { throw 'Migration did not complete. Keep maintenance active.' }

& $PhpPath bin/console.php upgrade-check "--config=$AppConfig" "--db-config=$MigrationConfig"
if ($LASTEXITCODE -ne 0) { throw 'Post-migration verification failed.' }
```

For a Unix/manual environment, the same implemented CLI contracts are:

```sh
php bin/console.php upgrade-check --config=/private/existing-app.env --db-config=/private/migration.env
php bin/console.php migrate --config=/private/existing-app.env --db-config=/private/migration.env
php bin/console.php upgrade-check --config=/private/existing-app.env --db-config=/private/migration.env
```

Execute and check each command separately. A later success does not establish that an earlier command passed.

### One-off Docker migration process

This is a **source-reviewed deployment procedure; Docker execution was not performed for this release verification**. It deliberately uses the database's recorded existing network, so migration does not require creating a replacement database or switching the live web network first. The database remains running while old app/worker writers are stopped.

First inspect the recorded database container using your host's Docker client. Check its actual network and MySQL mount, and compare them with the backup record. Then build the reviewed image from staging:

```sh
docker build -f Dockerfile.lan -t ec-ipoms:0.5.1-upgrade .
```

Run the preflight in an ephemeral container. Replace the network name and both absolute host paths below with the recorded values. The database-only DSN must resolve the existing DB endpoint on that network. The app's original private settings remain the source of keys/epoch:

```sh
docker run --rm --network EXISTING_DATABASE_NETWORK --entrypoint php \
  --mount type=bind,src=/private/existing-app.env,dst=/run/ecipoms/upgrade-app.env,readonly \
  --mount type=bind,src=/private/migration.env,dst=/run/ecipoms/migration.env,readonly \
  ec-ipoms:0.5.1-upgrade bin/console.php upgrade-check \
  --config=/run/ecipoms/upgrade-app.env --db-config=/run/ecipoms/migration.env
```

After a successful review, repeat that exact one-off command with `migrate` in place of `upgrade-check`, check its exit/result, then repeat `upgrade-check`. These two private mounts belong only to the temporary process. They are not copied into the image, added to the app service or placed in the persistent application storage volume. Use the host's correct path/quoting syntax on Windows. Do not expose a MySQL host port just to make these examples work.

The later LAN transition must retain the **same `COMPOSE_PROJECT_NAME` and actual `ec_ipoms_mysql` volume**. `compose.lan.yaml` is a standalone file; do not merge it with the loopback compose file/port override. Its named `ec_ipoms_runtime` volume replaces the earlier host-source storage bind. Back up and deliberately transfer any required non-secret application state; keep private configurations/key custody separate and preserve the original host storage. Starting the new service does not automatically copy old runtime files. Caddy volume/certificate trust and this storage transfer remain deployment work described in [DEPLOYMENT_LAN.md](DEPLOYMENT_LAN.md).

### What preflight establishes

`upgrade-check` is read-only and requires an existing tracked installation. `migrate` repeats its preflight before any DDL, so the separate check is not the only guard. It checks the required key encodings, deployment-epoch match, recognized migration IDs, order/state/checksums, and existence of tables belonging to applied migrations. It verifies the existing audit chain. Where records exist, authenticated decryption samples cover the authenticator, discount-proof and new invoice-buyer contexts without printing their contents.

For v0.4.0, the normal pending list is `004_cafe_catalog`, `005_billing_invoice` and `006_named_diners`; `one_time_access_reset_pending` is false. After success, 001–006 are applied and the pending list is empty. If your source or database shows another version, stop and reconcile it instead of deleting markers.

No sample can prove every original key matches. An empty audit chain or lack of ciphertext is explicitly reported as missing evidence. Preserve `TOKEN_PEPPER` and the original worker/backup keypairs from verified custody. An epoch/key/checksum/audit failure is a reason to restore the correct matched configuration or investigate integrity, not to regenerate keys, alter `system_state`, or repair the audit head to force acceptance.

## 5. Review the exact forward changes and grants

| Migration | Installed effect |
|---|---|
| `001_initial` | Original business/security schema and indexes; unchanged when already applied. |
| `002_pos_access` | Original terminal/PIN access extension; unchanged when already applied. |
| `003_small_cafe` | Original immutable physical counts and one-time profile-boundary invalidation; unchanged when already applied. |
| `004_cafe_catalog` | Nine new tables: `menu_categories`, `menu_item_profiles`, `flavor_profiles`, `order_item_profiles`, `session_entitlements`, `service_portions`, `service_stock_mappings`, `refill_service_details`, `catalog_imports`. No menu import is run by migration. |
| `005_billing_invoice` | Three new tables: `billing_settings`, `invoice_sequences`, `invoice_buyers`. Historical payments, invoice numbers and snapshot bytes are retained. |
| `006_named_diners` | Three new tables: `dining_rosters`, `dining_diners`, `refill_diners`. Existing groups retain their original clock; new paid groups require a named roster. |

The normal v0.4 upgrade retains all 53 legacy application tables and adds 15, for 68 application tables, plus the separate `schema_migrations` metadata table. It does **not** revoke existing authentication sessions or cancel pending approvals again. The original 001–003 metadata remains unchanged. Business Owner and Lead Operator remain the two effective profiles, with individual employee credentials/PINs and no attendance module.

If upgrading an earlier tracked release that has not applied 003, the original 003 behavior still applies once: previously active authentication sessions are revoked and pending approvals are cancelled, with rows retained. Complete the owner-custody and acceptance steps in [UPGRADE_0.4.0.md](UPGRADE_0.4.0.md) as well. Do not misinterpret this earlier boundary as a v0.4/v0.5-to-v0.5.1 reset.

MySQL DDL is not transactionally reversible. A failed forward migration may leave its additive tables and a `started` marker. Preserve the failure evidence, correct the cause, and resume using the same reviewed source/configuration. The runner verifies checksums and uses restartable creation. Do not drop partially created tables or remove history as an improvised retry. Repeated successful migration is a no-op for already applied IDs.

After schema creation, review the v0.5.1 grants in `deployment/privileges.example.sql` for all 15 tables added after v0.4 (or the three added after v0.5.0). Immutable `session_entitlements`, `refill_diners` and `catalog_imports` receive insert authority only; pending-order profile deletion is explicitly limited to its detail table, with application state checks preventing paid edits. The app still receives no migration-history write or DDL authority. Inspect actual grants and run acceptance using the normal restricted app account. The native MySQL suite exercised the example app, mail and expiry scopes, including append-only diner snapshots and expiry audit writes; it did not configure the café's actual accounts.

## 6. Complete owner configuration and acceptance before reopening

Run these implemented commands with the installed normal app/worker configurations and inspect each result:

```sh
php bin/console.php doctor --config=/private/existing-app.env
php bin/console.php audit-check --config=/private/existing-app.env
php bin/console.php mail-check --worker=/private/existing-worker.env
php bin/console.php mail-status --worker=/private/existing-worker.env
```

For a prepared LAN runtime, `--config` must identify that reviewed runtime profile where appropriate. Keep its keys/epoch unchanged. `mail-check` makes no SMTP connection and sends nothing. `mail-status` reads queue counts. Resuming the worker can send due messages, so enable exactly the intended schedule/container after the private paths and grants are confirmed. The automatic mail loop does not perform database migration or reseeding.

Before customer work:

1. Compare the maintenance-boundary staff/stock/payment/invoice/day/audit records. Confirm real owner hardware access, an employee password login, and that employee's personal PIN on an enrolled trusted browser.
2. Review the supplied 91-item import in **Menu & setup** as a freshly authenticated owner. Select the actual wing-piece inventory item or an explicitly new zero-stock item, review every price and any conflicts, and deliberately choose any legacy items to hide. Apply the reviewed plan once. Existing prices are not silently overwritten.
3. Confirm measured recipes/side portions and actual stock. The import knows wing piece counts only; pending/partial recipe coverage is not a complete food-cost or ingredient inventory. Historical sessions without saved side inclusions retain their original safe entitlement; current catalog edits do not add benefits to already paid groups.
4. Review **Billing settings before new live payments**. The upgrade does not infer registration or an approved serial range from a legacy `BILLING_MODE` flag. Without saved owner-reviewed settings, a legacy non-demo flag is exposed as configuration issues and future billing remains demo until actual registered settings are completed. Preserve original invoice series continuity; issue outstanding paid invoices and use an unused approved next range. Issued copies retain their original payment/snapshot facts. Never enter fabricated business, tax or permit details to clear a gate.
5. Rehearse sale, two paid groups at one table, named registration, separate per-person initial handoffs, named typed refills, PDF receipt retrieval and count/close behavior in an isolated acceptance database. Use real production records for read-only comparison; do not add fictional café sales or stock receipts to production.
6. Resume the reviewed web/worker schedule, verify due mail through an authorized real delivery check, and monitor the first operating period. Verify scheduler restart, phones/tablets, certificate trust, PDF receipt downloads, target-host grants and backup restoration on the actual deployment.

## 7. Rollback and evidence boundaries

Keep maintenance active if acceptance fails. Preserve the failed-upgrade database and logs for review. Restore the **matched prior database, prior source/dependencies/runtime, original private keys/configuration and corresponding storage** from the verified backup. Do not roll source back alone against a newer schema: preflight refuses unknown forward migrations. Do not attempt an undo by dropping 004/005/006 tables, resetting series or editing migration checksums. If business work has already resumed, identify and reconcile post-backup transactions before any restoration; that is a separate controlled recovery decision.

Executed current evidence includes the native MySQL v0.5.0-to-v0.5.1 baseline-preservation/migration/retry/concurrency suite, the focused catalog/session/inventory suite, source syntax/runtime checks and the separately recorded HTTP checks. `bin/console.php help` was executed to confirm the documented command contract; the migrator itself was exercised on isolated databases. These do not claim execution of the commands against a café installation. Actual Docker build/start/upgrade, host volume transfer, restoration, owner hardware, mobile trust, Gmail delivery, reboot scheduling and genuine billing registration remain deployment checks. See the current machine reports and [MYSQL_V051_TESTING.md](MYSQL_V051_TESTING.md) for their exact scopes.
