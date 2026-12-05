# v0.4 to v0.5 native MySQL upgrade verification

The current opt-in harness is `tests/mysql-v050.php`. Its machine-readable record is `tests/mysql-v050-results.json`. It uses an untouched **v0.4.0 source directory** to create the baseline through the original code in a separate PHP process. It then applies the additive v0.5 migrations and exercises the revised services. The older `mysql-upgrade.php` and `mysql-results.json` describe historical v0.3-to-v0.4 work; their access-reset expectations do not apply to this upgrade.

## Reproduce in an isolated test environment

Use PHP 8.4 with the normal project extensions, PDO MySQL, the locked Composer dependencies and `proc_open` enabled for the CLI. Provide a disposable **native MySQL 8.4** server bound only to loopback on an unprivileged port. This narrowly scoped harness expects that isolated server's initial test-only root account with no password. It does not load the cafe's `.env`, accept production credentials, or alter a non-test schema. These are test prerequisites, not deployment account instructions.

Extract the original v0.4 archive separately, preserving its `VERSION`, source, original migration files and test fixture definitions. Run:

```sh
php tests/mysql-v050.php --isolated-test --port=13316 \
  --baseline=/path/to/untouched-v0.4/EC-IPOMS
```

In environments with a separate network namespace per command, start the loopback server and this harness within the same command/process environment. The application connects using `mysql:host=127.0.0.1;port=13316;dbname=ec_ipoms_test_<random>;charset=utf8mb4`.

The script creates a uniquely named `ec_ipoms_test_*` schema and two random test principals. Private passwords, encryption keys and child process configuration are generated in memory and passed on stdin, not in command arguments or the report. Ordinary completion or failure removes only the created principals/schema and its private development mail files. An externally killed process may leave its specifically named temporary resources; review and clean those individually. The machine report records cleanup results.

## What is verified

The original source populates synthetic staff, password and PIN hashes, hardware-factor fixtures, active authentication and POS sessions, a terminal, orders, payments, immutable invoices, inventory receipts/movements/counts, an Unli session, encrypted identity/mail data, a pending approval and an audit chain. The harness compares **all 53 legacy application tables**, including empty tables, before and immediately after migration. It separately compares all migration001–003 checksums and metadata. No legacy row, session revocation or pending-approval cancellation is permitted in the v0.5 upgrade.

It verifies wrong-epoch rejection before DDL, a read-only matching preflight and no-op repeated migration. A later preflight also checks the new encrypted invoice-buyer context. Password/PIN login, existing sessions, legacy invoice bytes and a real PDF reprint are exercised after migration.

Operational cases then switch to a temporary principal using the exact application grants from `deployment/privileges.example.sql`. Native foreign keys and CHECK constraints must reject invalid new records; selected DDL and immutable-record deletes must be denied. Owner invoice settings, buyer encryption/redaction, serial reservation and invoice-only recovery run through that principal. A deliberately failing native trigger proves that invoice failure does not undo the paid order or repeat payment/stock/ledger effects.

Pairs of independent PHP/PDO processes test simultaneous requests for the same payment, invoice, stock receipt and wing refill. Separate paid cohorts concurrently join one occupied table; each retains its own entitlement and timer. Concurrent final cohort releases leave the table available only after the last group departs. The explicit owner menu import creates the supplied 91 profiles without replacing legacy menu rows, and a repeated import adds no duplicates.

The shared-table case also prepares a fries refill through the restricted application principal. Independent synthetic owner approvals configure the common portion recipe and flavor additions. It verifies the selected flavor only, combines a shared ingredient into one stock movement, preserves the base/addition/total snapshot, and rejects repeated preparation. Request replay and completion add no stock deduction. All test measurements are synthetic and do not establish the cafe's serving sizes or ingredient ratios.

The report checks a student-price/statutory-price substitution, non-multiplying financial summaries, balanced closing, audit integrity and inventory reconciliation. Downloading or replaying an invoice must not add payment or revenue entries. A separate mail principal uses the shipped worker grants, verifies key/epoch configuration and processes encrypted messages through a private **file sink** while password reads, financial writes and outbox deletion remain denied.

## Scope of the recorded result

The final report records **23/23 passing cases** on native MySQL **8.4.13** and PHP **8.4.27**. It compares all 53 legacy tables, applies 65 application and 4 worker GRANT statements to temporary principals, and verifies 3 encrypted contexts. Fourteen messages reached the private file sink and 3 expired. The final audit chain contains 101 events and inventory reconciliation reports no discrepancies. Both test principals and the unique test schema were removed. Read `tests/mysql-v050-results.json` for exact table hashes, concurrent outcomes, timestamps and cleanup. This is distinct from the earlier v0.4 result on MySQL 8.0.46.

The factor provider is explicitly synthetic. The suite does not verify genuine ID documents or government registry responses, real owner hardware keys, a cafe's production data or backup restore, production host/OS permissions, Gmail authentication/inbox delivery, scheduler installation/reboot, physical printers, BIR registration/approved invoice layout or EIS/PTI reporting. Two-process races are focused correctness checks, not sustained load, failover or performance certification. Target-machine checks remain necessary before operational use.
