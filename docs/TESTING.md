# Verification commands — v0.7.2

Use isolated synthetic data only. These runners do not need the café database, credentials, live SMTP or GCash. The current evidence and limits are in [VERIFICATION_v0.7.2.md](VERIFICATION_v0.7.2.md).

## PHP services

Use PHP 8.4 with the required project extensions plus PDO SQLite. Install the locked Composer packages for vendor-dependent runtime checks; do not update dependency versions merely to run these tests.

```sh
composer install --no-interaction --prefer-dist
composer test
node tests/reports-v064-ui.mjs
python3 tools/check_source.py
```

The maintained `composer test` runs the current account, installer/mail-worker, inventory, reports, table service, supplied payment QR, role boundaries, three-piece flavor portions, cashier discount review, closing preview freshness and expiry-review filtering, plus the compatible existing inventory and remote-configuration regressions. Filenames containing `v064` identify the feature branch where those tests began; the v0.7.2 verification manifest records their current executions.

The real historical upgrade test needs a separate, untouched extraction of the original v0.6.3 source:

```sh
php tests/upgrade-v070.php /absolute/path/to/untouched/EC-IPOMS-v0.6.3
```

It constructs a disposable populated database using that old source, then upgrades the same database with this source. It checks original records, migration hashes, encrypted records, audit history, diner clocks, additive table adoption, pre-migration maintenance checks and repeated migration.

## Frontend DOM integration

Follow [ui/FRONTEND_CONTRACTS.md](../tests/ui/FRONTEND_CONTRACTS.md). The suite loads actual application modules and fresh PHP-generated fixture responses into jsdom. It mocks HTTP, and does not establish browser layout or device compatibility.

```sh
ECIPOMS_DOM_MODULES=/absolute/path/to/test-dependencies/node_modules \
ECIPOMS_PHP=/absolute/path/to/php \
node --experimental-vm-modules tests/ui/frontend-contracts-v070.cjs
```

Run the additional interaction suites with the same environment variables:

```sh
node --experimental-vm-modules tests/ui/auth-ux-v071.cjs
node --experimental-vm-modules tests/ui/inventory-reports-v071.cjs
node --experimental-vm-modules tests/ui/workspace-ux-v071.cjs
node --experimental-vm-modules tests/ui/auth-ux-v072.cjs
node --experimental-vm-modules tests/ui/inventory-reports-v072.cjs
node --experimental-vm-modules tests/ui/workspace-ux-v072.cjs
node --experimental-vm-modules tests/ui/control-inventory-v072.cjs
```

`tests/ui/reports-and-qr-v070.cjs` is an earlier isolated Playwright runner for a host with Chromium. It is not marked passed here. In this revision, the CLI binary was unavailable and the supported cloud browser could not connect to the local preview; policy then blocked observation of its error page. No alternate browser workaround was used. The supplied QR payload was decoded locally with a valid checksum, but live receiving-account acceptance and camera scanning remain device checks. SMTP delivery, browser rendering, MySQL concurrency, Docker startup and backup restoration remain deployment checks.

## Upgrade orchestration

The shell orchestration suite exercises real private-profile and backup-file PHP helpers with mocked Docker and mysqldump commands. Choose runtimes that are actually installed:

```sh
ECIPOMS_PHP=/absolute/path/to/php ECIPOMS_UPGRADE_MODES=sh python3 tests/upgrade-system.py
```

Set `ECIPOMS_UPGRADE_MODES=sh,ps` and `ECIPOMS_PWSH=/absolute/path/to/pwsh` only when both runtimes are available. This does not turn the fixture into a real Docker, MySQL, Windows or restore test.

## Historical suites

The previous broad Composer command remains available as `composer test:legacy` for historical investigation. Some old fixtures assume invitation/MFA enrollment, every employee being a Lead Operator, usable undated stock, or only nine migrations. Those assertions do not describe current behavior and are not a current acceptance gate.

One compatible legacy inventory suite was explicitly rerun for this release: `inventory-v060.php` passed all 24 checks. `inventory-v062.php` was 16/24 in the previous v0.7.0 review and was not rerun for v0.7.2: five fixtures expected unknown-expiry stock to be usable; one constructed an invalid migration history by deleting 009 while retaining later migrations; one expected 94 menu items where untouched v0.6.3 already imports 91; one expected the retired preauth/MFA login flow. These failures are recorded rather than counted as passing or silently rewriting their evidence.

The historical `tests/ui/export-fixture.php` visual fixture was attempted during v0.7.2 work and fails in its obsolete catalog setup before rendering: it attempts receipt against item ID 0 after importing the supplied catalog. It is not used by the maintained DOM fixture or CSV runner and is not counted as passing. This does not establish a failure in production receiving.
