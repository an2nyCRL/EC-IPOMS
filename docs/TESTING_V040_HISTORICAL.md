> Historical v0.4 evidence only. See TESTING.md and RELEASE_VERIFICATION.md for v0.5.

# Testing and actual verification — v0.4.0

## Current evidence

The authoritative release result index is **`docs/qa/v0.4.0-verification.json`**. It lists exact counts and file hashes for the current test evidence. Files under older `docs/qa/` entries and the original `tests/ui/` captured-response harnesses remain historical; they are not v0.4.0 acceptance results and must not be added to the current totals.

The verification environment used **PHP 8.4.27**, native PDO SQLite and PDO MySQL, installed Composer dependencies, **MySQL 8.0.46/InnoDB**, and **Chrome 156.0.8078.47** through Playwright. SQLite service/browser fixtures contain synthetic accounts, prices and email proofs and explicitly inject a test WebAuthn provider. The MySQL server and test principals were disposable and local. No actual café database, customer records, owner hardware, Gmail credential, real message delivery or production service was used.

## Reproduce the core checks

Install from `composer.lock` first. Use PHP 8.4 with `pdo_sqlite` for the preferred isolated test adapter. The original Linux SQLite FFI fallback is retained for compatible environments; it is test-only and is not required by production.

```sh
composer validate --strict
composer check-platform-reqs
composer audit
composer test
php tests/vendor-smoke.php
python3 tools/check_source.py
```

The Composer service command covers domain, corrective, security/maintenance, terminal, small-café, upgrade-preflight and mail checks. The upgrade guide describes the preflight cases in detail. The scripts write their current result JSON under `tests/`. Failures must return nonzero; do not substitute historical files for a failed rerun.

| Test source | What it verifies |
| --- | --- |
| `tests/run.php` | Prices/discounts, immutable invoices, payment/refund integrity, Unli lifecycle, penalties, inventory/finance and ownership invariants |
| `tests/corrective.php` | Older unfinished records, paging/history visibility, exact retry lookups, catalog/reorder rules, persistent credential cooldowns |
| `tests/security-and-tools.php` | Owner recovery restrictions, revocations, paired email proofs, consent changes, recovery notice hold, migration guards and authenticated backup framing |
| `tests/terminal-access.php` | Enrolled-device/PIN boundary, rate limits, idle/absolute expiry, revocation, role restrictions, operator attribution and repeated operations |
| `tests/small-cafe.php` | Effective two-profile model, approved simple onboarding/resume, ordinary recovery, owner restrictions, counts, closing, optional owner-candidate hardware preparation without automatic promotion |
| `tests/upgrade-preflight.php` | Read-only checks before DDL, key/epoch/checksum/schema/integrity mismatch refusal, additive migration resumption, idempotent rerun and CLI boundaries |
| `tests/mail-worker.php` | Private outbox, Gmail format validation, key/epoch checks, no-send checks, leases/retries, expiry, stale/consumed proofs and sanitized errors |
| `tests/vendor-smoke.php` | Real installed PHPMailer construction/preSend, OTPHP, WebAuthn option serialization, QR rendering and AWS client construction; no external sends/requests |
| `tools/check_source.py` | All delivered PHP syntax, JS parsing, class/autoload paths, real factory/test-provider isolation and public-root boundaries |

A service assertion can verify a real SQL transition without testing a hardware key's cryptographic ceremony. A vendor constructor or generated email is not a delivered message.

## Actual browser and HTTP kernel

The current browser harness is `tests/http/small-cafe-browser.cjs`. It starts an isolated PHP HTTP kernel using the existing application/services, launches Chrome/Chromium, drives the actual UI and cleans its generated credentials/database. It does not substitute mocked API responses. It checks owner preauthentication, employee invitation/email/password/PIN setup, PIN terminal enrollment, Lead UI/API authority, receiving/counts, sale/change/receipt, all report types, kitchen/session/flavor screens, balanced closing, mobile/desktop fit and lock/switch attribution.

Install Playwright for the test runner and provide an installed compatible browser. Example on a disposable Linux development machine:

```sh
PHP_BINARY=/path/to/php CHROMIUM_EXECUTABLE=/path/to/chrome node tests/http/small-cafe-browser.cjs
```

It writes `tests/browser-results.json`. Optional `ECIPOMS_UI_OUTPUT` selects a local screenshot directory. Screenshots from this revision are internal visual QA and are not shipped in the source ZIP. Browser sandboxing is enabled by default; `ECIPOMS_UI_NO_SANDBOX=1` exists only for an already isolated disposable runner and was needed by this restricted verification environment. Never expose `tests/http/router.php` or its fixture helpers from a live server.

Native confirmation dialogs are explicitly accepted only for the intended lock action. Tests wait for authoritative report/closing content; earlier harness timing/confirmation failures were corrected and are not represented as passing application checks.

## Native MySQL upgrade, privileges and concurrency

`tests/mysql-upgrade.php` is opt-in. It creates a randomly named temporary schema and separate temporary application/worker users, seeds original v0.3 data and runs migration 003. It compares preserved IDs, credentials, ciphertext, invoices, transactions and audit rows, apart from the documented one-time session and pending-approval invalidation. It then runs operational paths with the actual grants in `deployment/privileges.example.sql` and checks denied worker access. Parallel child processes exercise selected payment, invoice, inventory and refill races.

Use only a disposable local MySQL test server. Follow `docs/MYSQL_TESTING.md` for the explicit `--isolated-test`, local `--socket` and original `--baseline` arguments. It requires a separate local test-only MySQL root account for its generated schema/users; it never reads the application's deployment credentials. The test drops only its generated resources and cleans temporary secrets. Do not point it at a business database. Results are `tests/mysql-results.json`.

These checks passed against **8.0.46**. The deployment target is **8.4**. Repeat against that target, its configured isolation mode, actual application/worker principals and representative load. This selected concurrency suite is not an exhaustive database stress or failure test.

## What remains outside local verification

Real owner hardware and trust configuration; Gmail credential validity, SMTP/inbox/bounce/quota behavior; Windows/Linux automatic scheduler installation and reboot; final HTTPS trust and proxy configuration; Docker image build; actual printer/cash drawer; real noncash payment/refund evidence; independent audit store; full MySQL restore and later-revocation reconciliation; business/fiscal acceptance and penetration review.

`mail-check` is deliberately non-sending. A development `.eml` file and an SMTP `accepted` queue status are distinct from recipient inbox arrival. Retain that distinction in deployment records.
