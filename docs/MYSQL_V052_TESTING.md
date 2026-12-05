# Native MySQL v0.5.1-to-v0.5.2 verification

Current evidence is tests/mysql-v052-results.json: 22 passing cases using MySQL 8.4.13, PHP 8.4.27/PDO MySQL, explicit test factors and untouched delivered v0.5.1 source. It is not a test of the user's installed database or real Docker daemon.

## Isolation requirements

Start a completely separate disposable MySQL 8.4 server with a new temporary datadir, bound to 127.0.0.1 on an unused high port. The harness assumes this temporary server's local root account with an empty password. This belongs only to the newly initialized disposable test server; do not alter an installed account/password to satisfy it. The harness creates a random ec_ipoms_test_... database and temporary users, then removes them and its private fixture directory. Stop/remove the separate server/datadir after the run.

Use the earlier [MYSQL_V051_TESTING.md](MYSQL_V051_TESTING.md) isolated-server procedure for binary/library-path guidance. Keep the baseline in a separate untouched directory and install its lockfile dependencies if needed. Do not overwrite a working project to reconstruct it.

```sh
php tests/mysql-v052.php --isolated-test --port=YOUR_DISPOSABLE_HIGH_PORT --baseline=/absolute/untouched-v0.5.1/EC-IPOMS
```

The script checks a loopback DSN, random test-schema pattern, MySQL 8.4 and baseline VERSION 0.5.1. These guards are not permission to run on a real installation. Do not use public forwarding or the café endpoint.

## Evidence

- Original v0.5.1 is populated with synthetic sales/invoices/PIN/named-diner/refill history. A wrong epoch rejects before DDL. Applying 007 preserves every original row across 68 tables and all six old migration markers.
- Native constraints establish the physical 71-table, 628-column, 118-FK schema and repeat-safe migration, retaining login/PIN/invitation/approval/named-time evidence.
- ControlSetup prepares private files, generated SQL is applied on the disposable server, mismatched profiles and excess runner privileges are rejected, and exact restricted grants enable without exposing generated secrets.
- The runner cannot read passwords/PINs/tokens/finance or mutate business/history. The app cannot change immutable command identity or runner result fields.
- Independent processes test same-key admission, two runners/one synthetic action, and both day-open versus stop orderings under MySQL's actual advisory mutex.
- An actual MySQL trigger injects invoice-generation failure after payment commit. One payment/ledger/stock deduction survives; later invoice retry creates one snapshot. The lifecycle gate does not add an outer transaction that rolls back settled payment.

Docker changes here use NativeFakeApp, a shared test-only adapter. The separate 28-case protocol suite tests the production HTTP parser/allowlist through a loopback transport double. Neither proves Unix-socket access or daemon execution; those remain target acceptance in TABLET_CONTROLS.md.
