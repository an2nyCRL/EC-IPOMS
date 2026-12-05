> Historical v0.3.0 release notes. Current behavior, profiles, onboarding, Gmail setup and verification are documented by README.md, TESTING.md and UPGRADE_0.4.0.md. Earlier restrictions or pending-check statements below describe that historical build.

# Simpler POS access - v0.3.0

This release adds everyday **staff selection + personal six-digit PIN** on an enrolled cafe browser. It does not replace the independent identity checks used for account/security management.

## Two separate access modes

| Mode | Entry | Permitted use |
|---|---|---|
| POS terminal | Authorized browser cookie + employee + PIN | Role-permitted order/payment/invoice, initial-batch/session/refill and penalty operations. Cashier may request/execute an independently approved pending-order change. |
| Back Office | Own username + password + enrolled authenticator | Existing role permissions; sensitive actions retain fresh-factor and independent approval checks. Administrators and owners use only this full login. |

A PIN session never becomes a Back Office session by presenting a factor or changing a browser field. Staff switch explicitly to full sign-in. All staff still complete email verification, one-time account/MFA enrollment and independent approval. Authenticator setup remains for recovery and occasional account/security work; ordinary daily POS unlock does not request it. No owner, administrator, or developer can view an employee's PIN, change it for them, or choose their account password.

## Set up once

1. Sign in with your own complete account credentials. An operational employee opens **My account -> Set / replace my POS PIN**, enters the current account password, verifies the emailed code and chooses a six-digit PIN twice. Fresh factor verification is requested only if needed for this sensitive setup. The development mail worker must run to deliver the local test message.
2. An administrator signs into the actual cafe browser, opens **POS terminals -> Enroll this browser**, names it and confirms it is business-controlled. Fresh MFA is required. Enrollment signs the administrator out; staff never inherit administrative authority.
3. Staff choose their name on the terminal screen, enter their PIN and press **Unlock**. **Lock / switch staff** ends that operator session but keeps the terminal enrolled.
4. Administrator/owner work, refunds, payment corrections, reports/closing, account administration and signing approvals use **Back Office sign-in**. Open the business day there before the first cashier payment. Do not share an administrator profile with the cashiers.

A new demonstration seed also generates a random `pos_pin` for cashier, lead and kitchen in the local private `storage/private/demo-access.json`. This explicit development seed is not a production PIN-assignment endpoint. The demo admin still needs its password and authenticator, opens the day, then enrolls the browser. An existing populated database must NOT be reseeded; its staff use self-service PIN setup.

## Lock, expiry and permissions

POS sessions lock after 120 seconds without non-polling activity, or after eight hours absolutely. Status polls cannot keep an unattended terminal signed in. There is one current operator per enrolled terminal: another unlock revokes earlier operator sessions for that terminal. Staff changes also clear browser drafts, cached records and security dialogs; they do not erase saved transactions. Management sessions retain their 15-minute idle and eight-hour absolute limits.

Browser enrollment expires after 30 days or explicit revocation. The random 256-bit device secret is in an HttpOnly, SameSite=Strict, host-only cookie (Secure on required production HTTPS), never localStorage or a URL. The database stores its keyed digest. It is a **revocable bearer credential, not hardware attestation or personal MFA**. A stolen terminal cookie plus a compromised employee PIN remains a risk; restrict physical/browser access, use HTTPS and revoke lost browsers. A copied cookie cannot be reliably distinguished from the original browser by this design. Enrollment is limited to 20 current devices and is audited/notified to owners.

PINs are hashed with Argon2id over a staff-bound keyed digest, not stored or emailed in readable form. Repeated digits and simple sequences are rejected. Each staff account has its own credential; the system does not globally deduplicate all chosen PIN values. Login selects the identity first. Budgets persist across restart and identity selection: five attempts per staff, 30 per terminal and 60 per source address per five-minute window, with a 15-minute cooldown at exhaustion. Successful staff verification resets that staff budget, not terminal/source totals. Throttling does not permanently deactivate an account.

Password/email changes, recovery, role/status changes and incident quarantine revoke access and disable the operational PIN. After the appropriate account recovery/reactivation, the employee sets a new PIN through the verified self-service route. PIN replacement revokes prior POS sessions but does not change the account password, email, role or owner capability. Terminal revocation invalidates linked sessions on the next protected check; already committed work is preserved. A request already admitted before a concurrent revocation can finish its transaction.

The PIN route allow-list is `TerminalAccess::ROUTES`. Module `Gate` checks also reject POS scope unless explicitly operational, even where the API is invoked directly. Independent approvals remain bound to the requester, record version and payload. A staff member cannot approve an operation using a second person's PIN.

## Upgrade from the packaged v0.2.0

Back up the database and private configuration. Stop the app/worker, replace the source as a complete version, and retain `.env`, `storage/private/`, and your existing database volume. Do not regenerate installation keys, run `seed-demo`, or use `docker compose down -v`. Existing `vendor/` and a genuine `composer.lock` belong to your installation; preserve/review them and run Composer's normal checks, not `--ignore-platform-reqs`.

From the project root, with Docker running:

```sh
docker compose stop app
docker compose run --rm app php bin/console.php migrate
docker compose run --rm app php bin/console.php doctor
docker compose run --rm app php tests/vendor-smoke.php
docker compose run --rm app composer audit
docker compose up -d app
```

Only proceed to normal use if the commands succeed. Native PHP uses `php bin/console.php migrate` with the existing private configuration and a migration-capable database principal. Production grants also need the new table grants in `deployment/privileges.example.sql`. The runtime does not receive DDL permission. `002_pos_access` adds three tables and preserves the checksum of `001_initial`. Do not import the full initial SQL over an existing database. MySQL DDL may commit independently; the migration is restartable, not falsely atomic. A different legacy schema needs a reviewed importer.

Close/reload old browser tabs after the upgrade. No PIN or terminal is silently trusted on migration. Existing accounts/history remain in place; add PINs/enrollment explicitly. The migration has been exercised only through the isolated SQLite adapter in this environment; run the documented MySQL acceptance check before live rollout.

## Regression evidence and remaining gates

`tests/terminal-access.php`, the additional terminal HTTP cases in `tests/http/run.py`, and `tests/ui/terminal_visual.py` cover the new policy, denied routes, account-switch cleanup, terminal revocation/expiry, PIN replacement, cooldown and layout. The tests use the existing isolated SQLite driver and injected fixture factor provider. UI checks use the actual JS/CSS with captured or controlled API responses. They are not real MySQL concurrency, physical-key, SMTP delivery, Docker/TLS or complete restore verification. See `docs/qa/simplicity-summary.json` for the executed counts. Previous corrective tests remain included.

No new Composer package is introduced by this revision. Dependency resolution, a genuine lockfile, the real sender, MySQL and hardware verification remain installation/release gates. This release is not a guarantee of zero defects or certification for live cafe billing.
