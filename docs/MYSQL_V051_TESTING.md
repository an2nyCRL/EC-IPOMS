# v0.5.0 to v0.5.1 native MySQL upgrade verification

The current harness is `tests/mysql-v051.php`; its recorded result is `tests/mysql-v051-results.json`. It starts from an untouched **v0.5.0** directory, uses that source in a separate PHP process to create the baseline, and then applies migration006 from this release. Historical v0.5.0 and v0.4 test reports remain separate evidence for their corresponding source versions.

## Reproduce in a disposable environment

Use PHP 8.4, PDO MySQL, the normal project extensions, locked Composer dependencies and CLI `proc_open`. Start an isolated **native MySQL 8.4** server on a loopback, unprivileged TCP port. The harness intentionally accepts only that disposable server's initial test-only root account with an empty password. It does not load the cafe configuration or accept production database credentials. This is a test setup, not a deployment account policy.

Keep the original v0.5.0 directory separate, including its source, `VERSION` and unchanged migrations001–005. Run from the revised project:

```sh
php tests/mysql-v051.php --isolated-test --port=13316 \
  --baseline=/path/to/untouched-v0.5.0/EC-IPOMS
```

If commands run in separate network namespaces, start the disposable server and harness in the same command environment. Connections are restricted to a randomly named `ec_ipoms_test_*` schema on `127.0.0.1`; the CLI refuses a different baseline version.

The harness generates three temporary database principals and cryptographic test material in memory. It passes child configuration through stdin. Completion or handled failure removes the generated principals, schema and private file-sink mail. An externally killed process may require cleanup of its specifically named resources. The separate server launcher must stop its server and remove its temporary datadir.

## Upgrade and authorization evidence

The baseline includes synthetic staff/password/PIN credentials, active authenticated sessions and terminal enrollment, paid orders, immutable invoices, buyer ciphertext, stock receipts/counts/movements, an Unli group, pending approval, encrypted outbox and audit records. All **65 original application tables**, including empty ones, are read and compared before and immediately after migration006. The existing five migration records and original source checksums are compared too. The upgrade must add only the three empty named-diner tables; it must not rename customers, revoke existing logins, cancel approvals or rewrite historical rows.

A wrong deployment epoch must fail before schema mutation. Matching preflight is read-only, repeating migration is a no-op, and the preserved PIN/password accounts remain usable. Old invoice content and billing settings remain byte-preserved; downloading its real PDF adds no payment, ledger, stock or invoice row.

Subsequent operations use a temporary database user with the exact shipped application grants. The suite verifies foreign keys and CHECK constraints, owner settings and operator restrictions, while DDL, immutable deletes and modification of refill-diner snapshots stay denied. The immutable links intentionally receive SELECT/INSERT privileges only. Pending-round reads use a current shared read while the paid cohort is locked, without adding UPDATE privileges to those links.

## Named service and concurrency evidence

Two independent PHP/PDO processes exercise duplicate payments, invoices, receipts, roster registration, first handoff, refill requests and concurrent final group departures. A paid roster is created once, each customer receives one stable slot, and the initial handoff starts exactly 7,200 seconds without another stock movement. Different paid cohorts can occupy the same physical table while retaining their own packages and clocks.

A pair of **different operators and different submission keys** attempts another wing round for the same diner; one request is accepted and the overlap is rejected. Normal runtime uses READ COMMITTED. A separate stress case explicitly selects REPEATABLE READ for one overlapping transaction, retaining an old snapshot while another operator ends a customer. The current service validation must reject a refill for that ended customer even though a plain read in the old transaction still sees the earlier active value. No added request or stock deduction is permitted.

The actual scheduled-maintenance function is also executed through the restricted expiry principal. At the exact two-hour boundary it ends a served diner but leaves the other paid, unserved diner waiting, the initial batch ready and the table occupied. It neither starts an unserved person's clock nor releases that table prematurely.

Side-portion checks use owner-approved synthetic recipes. They verify package eligibility, one selected fries flavor, combined base/flavor ingredient deductions, immutable portion snapshots, and no repeated deduction on retry or completion. These quantities are test fixtures and do not establish the cafe's real recipes.

## Finance, mail and limits

The suite exercises invoice-only failure/retry without repeating payment, encrypted buyer data and public redaction, statutory/student-price comparison, non-multiplying sales summaries, balanced closing, final inventory reconciliation and the audit chain. Its mail principal processes preserved encrypted messages into a private **file sink**, with password reads, financial writes and outbox deletion denied. This is not Gmail delivery evidence.

The final recorded execution passed **27/27 cases** on MySQL **8.4.13** and PHP **8.4.27**. It applied 68 application, 4 mail and 10 expiry GRANT statements to temporary principals. All three principals and the unique schema were removed; the isolated launcher stopped the server and removed its datadir.

Read `tests/mysql-v051-results.json` for the exact result count, runtime versions, table hashes, granted/denied operations, concurrent outcomes and cleanup. The test uses synthetic factor assertions; it does not exercise a genuine owner security key or prove an ID document authentic. The cafe's database, backup restore, actual host/OS permissions, Android browser, network/firewall/TLS, physical-device power-on, Gmail authentication/inbox delivery, installed scheduler/reboot, BIR registration or authorized invoice format still require deployment checks. Focused two-process races are not sustained load or failover testing.
