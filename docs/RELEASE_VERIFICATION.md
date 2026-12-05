> Current v0.7.2: see [the feature guide](RELEASE_v0.7.2.md), [update instructions](../UPDATING_v0.7.2.md) and [verification](VERIFICATION_v0.7.2.md). The older material below is historical context, not the current account or installation workflow.

# Verification index

Current release: **v0.6.1**, see [VERIFICATION_v0.6.1.md](VERIFICATION_v0.6.1.md) and `docs/qa/v0.6.1/verification.json`. The focused non-VAT checks are not combined with prior results. The [v0.6.0 report](VERIFICATION_v0.6.0.md) retains its historical 594-check evidence.

---

# Release verification — v0.5.2

Verified 18 November 2026; user-facing timezone Asia/Manila. **678 current checks passed, 0 failed.** The count includes source and configuration inspections, test doubles and one static PowerShell review; it does not represent 678 actual-device/deployment cases. Fifteen static UI views and the rendered document review are reported separately.

| Current suite | Passed | Evidence |
|---|---:|---|
| Core domain | 45/45 | `tests/last-results.json` |
| Corrective regression | 21/21 | `tests/corrective-results.json` |
| Access/security/maintenance | 14/14 | `tests/security-results.json` |
| Personal PIN/terminal | 31/31 | `tests/terminal-results.json` |
| Small-cafe profiles/onboarding | 21/21 | `tests/small-cafe-results.json` |
| Catalog/cohorts/recipes | 32/32 | `tests/cafe-catalog-results.json` |
| Billing/invoices | 28/28 | `tests/billing-invoice-results.json` |
| Defense billing/ID review | 20/20 | `tests/defense-billing-results.json` |
| Named diners/operator inventory | 31/31 | `tests/diners-inventory-results.json` |
| Defense sample menu setup | 18/18 | `tests/defense-setup-results.json` |
| Safe upgrade preflight | 10/10 | `tests/upgrade-preflight-results.json` |
| Mail worker/private file transport | 17/17 | `tests/mail-results.json` |
| Teaching owner | 9/9 | `tests/demo-owner-results.json` |
| LAN configuration guards | 14/14 | `tests/lan-results.json` |
| Pinned vendor integration | 6/6 | `tests/vendor-results.json` |
| Actual HTTP routes | 77/77 | `tests/http-results.json` |
| Actual local HTTPS boundary | 9/9 | `tests/https-results.json` |
| Source DOM interactions | 26/26 | `tests/dom-results.json` |
| Syntax/source structure | 8/8 | `tests/source-check-results.json` |
| Compose model parsing | 9/9 | `tests/compose-results.json` |
| Start helper guards (23 executed shell +1 static PowerShell) | 24/24 | `tests/start-lan-results.json` |
| Lifecycle services and admission | 35/35 | `tests/service-control-results.json` |
| Fixed Docker HTTP protocol with test-only loopback transport | 28/28 | `tests/docker-control-protocol-results.json` |
| Native MySQL0.5.1 to0.5.2 preservation/setup/concurrency | 22/22 | `tests/mysql-v052-results.json` |
| Restricted control HTTP surface | 40/40 | `tests/control-surface-http-results.json` |
| Receipt HTTP/PDF/QR boundary | 18/18 | `tests/receipt-http-results.json` |
| Receipt source DOM interactions | 18/18 | `tests/receipt-dom-results.json` |
| Control source DOM interactions | 26/26 | `tests/control-dom-results.json` |
| Independent control/receipt HTTPS routing | 14/14 | `tests/control-https-results.json` |
| Actual readiness HTTP endpoint | 7/7 | `tests/health-results.json` |

## Direct evidence and its limits

PHP 8.4.27 ran the actual modules and HTTP kernel with isolated SQLite fixtures and explicitly test-only hardware-factor providers. The real pinned Dompdf 3.1.6 generated downloaded PDFs. Receipt copies preserve saved invoice/financial/stock rows, strip private customer/beneficiary evidence, enforce expiry/rotation/CSRF and use the new receipt landing route. No camera or Android download dialog was exercised.

Native MySQL 8.4.13 installed the untouched delivered v0.5.1 baseline and applied007. All68 old table contents and six prior migration markers were preserved. It verified the physical 71-table/628-column/118-FK schema, restricted app/runner grants, private prepare/apply/enable flow, excess-privilege rejection, concurrent same-key jobs and runners, both stop-versus-open race orders, and payment commit/invoice-failure recovery. Docker actions in this suite use a shared fake adapter, not a daemon.

The fixed Docker client passed 28 protocol tests against a test-only loopback HTTP adapter. Production remains fixed to `/var/run/docker.sock` and has no configurable test transport. Unix-socket creation was unavailable in this environment; no real socket/daemon action is asserted. The privileged runner permits only the pre-existing labeled app container; compromising that runner would still expose privileged daemon authority.

Caddy 2.11.9 ran actual HTTPS tests with temporary CA trust explicitly supplied to the client. In the new 14-case separation suite, two PHP processes served app and control surfaces. Stopping the actual app PHP process left control authentication and saved PDF downloads available, sales APIs returned 503, root redirected once, and stopping control too returned 503 without loops. This proves HTTP separation, not Docker scheduling or café reachability. The actual readiness endpoint passed 7 cases, including healthy startup while sales admission is closed.

Compose 5.8.0 parsed the actual models and optional overlay with synthetic profiles. The POSIX start helper ran 23 cases with a fake Docker command; PowerShell was inspected only. No image build, container start, actual volume or host upgrade was executed here.

The actual app.js and control.js ran in jsdom 31.0.1. Current interactions include 18 receipt cases, 26 control cases and 26 existing application cases. Control tests include confirmations, duplicate taps, same-key uncertain retries, expired access, owner hardware stage, personal PIN UI, cached-page reload and local logout locking without a false revocation claim. WeasyPrint 70 rendered 5 receipt and 10 control layouts at 390/820px, visually inspected with no observed clipping/overlap. This does not verify browser focus, touch, scrolling, camera, native dialogs or actual device rendering.

## Upgrade and deployment boundary

Original migration 001–006 bytes match the delivered baseline.007 adds three tables without rewriting existing history. Preserve the actual database volume/project, private keys, epoch, owner factors and Gmail worker files. Follow UPGRADE_0.5.2.md, then TABLET_CONTROLS.md for the optional private controller setup.

The actual host still must build/run the stack, exercise the fixed Docker API and healthcheck, verify labels/socket access, test tablet Stop/Start/Restart, install/trust HTTPS, scan a QR and save its PDF, and confirm reboot/backup restoration. A powered-off host cannot serve its own browser launcher. No real Gmail delivery, government ID authenticity, hardware-key ceremony, BIR registration or owner confirmation of fictional defense assumptions is claimed. Academic approval remains separate from engineering test results.

Composer strict validation/platform checks pass. The live audit reported no known advisories or abandoned packages during this revision, and its lockfile is unchanged from v0.5.1. Current PHP syntax covers 100 files plus both JavaScript sources. Current result hashes and the runtime source fingerprint are in `docs/qa/v0.5.2-verification.json` and `source-manifest.json`. Historical verification JSON/old native/browser reports remain provenance and are excluded from this total.
