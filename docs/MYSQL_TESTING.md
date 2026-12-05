# Historical v0.4 MySQL upgrade and integration test

**Historical evidence only:** this page and `tests/mysql-results.json` describe the delivered v0.4.0 source and the v0.3-to-v0.4 upgrade. The current v0.4-to-v0.5 native MySQL 8.4 procedure and result are in [MYSQL_V050_TESTING.md](MYSQL_V050_TESTING.md) and `tests/mysql-v050-results.json`. Run this historical harness only with the historical v0.4 source; its expected migrations and deliberate session-reset assertions do not describe v0.5.

`tests/mysql-upgrade.php` is an opt-in test for a separate, disposable MySQL 8.x server. It never loads the café's `.env`. Do not point it at a production server. Its report is `tests/mysql-results.json`; that report distinguishes executed checks from deployment work.

## Prerequisites and command

Use PHP 8.4 with the normal project extensions, `pdo_mysql`, `pdo_sqlite` (or the test FFI SQLite adapter), the locked Composer dependencies, and `proc_open` available in the CLI. Extract the original EC-IPOMS v0.3.0 source archive into a separate directory. The baseline directory must contain its original `VERSION`, `bootstrap.php`, `database/` and `tests/Fixtures.php` files. Keep that baseline unchanged.

The disposable server must be reachable through a local Unix socket, with a local test-only `root` account and no password. This is a narrowly specified harness for an isolated test server, not instructions for configuring a café database account. Disable TCP access to that server. The harness has no option to read a deployment password or a production configuration file.

```sh
php tests/mysql-upgrade.php --isolated-test \
  --socket=/path/to/disposable-mysql.sock \
  --baseline=/path/to/original/EC-IPOMS
```

The script creates a random `ec_ipoms_test_*` schema and two random test principals. Their passwords and application encryption keys are generated in memory and passed to child processes through stdin, never command-line arguments. It removes only the principals and schema it created, plus its private test mail files, on ordinary success or failure. An externally terminated process may need cleanup of its explicitly named test schema/principals; never use broad deletion commands. The report records whether cleanup completed.

## What the harness executes

The original v0.3.0 code runs in an independent PHP process to install migrations 001 and 002 and populate synthetic accounts, personal PINs, a terminal, orders, payments, immutable invoice snapshots, an Unli session, inventory movements, encrypted proof and notification records, a pending approval and an audit chain. The current code then applies migration 003 on that actual MySQL schema.

The harness first checks that a mismatched deployment epoch refuses the upgrade without schema or row changes. With the original configuration, the read-only preflight verifies the existing audit chain and encrypted samples. The harness then compares every preexisting table row before and after migration, including password/PIN hashes, ciphertext and immutable invoice/audit bytes. It permits only the deliberate revocation of old authentication sessions and cancellation of old pending approvals. It also verifies unchanged original migration files/checksums/metadata, intact historical role IDs, retained staff credentials, continued owner hardware preauthentication, and a no-op migration rerun.

Subsequent operational tests use a separate account with the exact application grants from `deployment/privileges.example.sql`. The checks include payment rollback, three pairs of independent concurrent PHP/PDO requests (same payment, same invoice and same stock receipt), personal-PIN kitchen/refill/session work, stock counts with stale-version rejection, reporting and balanced closing. They verify actual MySQL foreign keys and CHECK constraints and rejection of selected prohibited runtime operations.

A second account uses the exact mail-worker sample grants. It validates keys and epoch, reads queue status, claims and finishes leased jobs, and writes a private development file sink. It must be unable to read password hashes, write payment records or delete outbox records. This is a real database privilege test; the file sink performs no SMTP connection or delivery.

## Verification recorded for the historical v0.4 revision

The supplied report records **18/18 passing checks** on **MySQL 8.0.46-0ubuntu0.24.04.3** with PHP **8.4.27**. It compared all 52 existing application tables, including empty tables, and separately checked original migration metadata, from a baseline containing six accounts, three PIN credentials, two paid orders/invoices and 25 audit events. The operational tests used 53 sample application GRANT statements; the worker used four. Eight preserved messages reached the private file sink and three consumed proofs expired without output. Both temporary principals and the test schema were removed.

These checks do not establish a production backup/restore drill, MySQL 8.4 compatibility, actual deployment OS/file permissions, Windows Task Scheduler or systemd installation, sustained multi-terminal performance, a real owner hardware-key assertion, Gmail authentication or inbox delivery. The factor provider is explicitly synthetic. Complete the target-machine checks described in the upgrade and mail setup guides before operational use.
