# EC-IPOMS v0.7.5 verification

This record describes the checks executed on **4 December 2026** against the v0.7.5 source. Native application tests used **PHP 8.4.28**, real sodium/Argon2id and disposable PDO SQLite databases. SMS delivery was replaced with an injected fake or an in-process transport mock. No café account, provider account or installed café database was used.

Older version numbers in maintained test filenames identify the scenario's origin. The results linked below were freshly executed for this release. Source hashes, runner hashes, raw logs and execution metadata are retained where recorded by each runner. Packaging and final archive/source-integrity checks are recorded separately by the release builder in `verification.json`.

## Results and evidence boundaries

| Gate | Fresh result | What the evidence covers |
| --- | --- | --- |
| Native service suites | **356 passed, 0 failed across 19 suites** — [report](qa/v0.7.5/service-results.json), [runner](qa/v0.7.5/run-services.py) | Maintained staff/owner, installer, inventory, reporting, table service, role, remote-profile, QR, Unli portion, discount and closing scenarios, plus SMS lifecycle, transport and private settings. Synthetic records, real application services and native cryptography; SQLite or temporary files. |
| Owner HTTP boundary | **10 passed, 0 failed** — [report](../tests/owner-http-v073-results.json), [runner](../tests/owner-http-v073.py) | Actual Kernel/services over loopback HTTP, isolated sessions and SQLite. Authorization, origin/CSRF, invite acceptance/replay, deactivation, self-sign-out and last-owner protection. |
| SMS HTTP boundary | **8 passed, 0 failed** — [report](../tests/sms-http-v075-results.json), [runner](../tests/sms-http-v075.py) | Actual HTTP routes and services: capability privacy, origin/CSRF, required phone proof, encrypted queue, one-time/context-bound verification, generic recovery, password reset and session revocation. Delivery is injected. |
| Maintained frontend contracts | **150 DOM checks passed, 0 failed** — [report](qa/v0.7.5/frontend-results.json), [runner](qa/v0.7.5/run-frontend.py) | Actual application JavaScript in jsdom, synthetic PHP-generated fixtures and mocked APIs. Navigation, forms, roles, draft retention, owner flows and operational controls. No rendered browser. |
| SMS account interface | **38 passed, 0 failed** — [report](../tests/ui/sms-verification-v075-results.json), [runner](../tests/ui/sms-verification-v075.cjs) | Actual account module in Node 24.22.3/jsdom 31.0.1: registration/recovery/owner acceptance, same-browser guidance, timers, resend, loading, stale responses, inline errors, password controls and account sign-out. APIs and clocks are synthetic. |
| Stylesheet contracts | **15 passed, 0 failed** — [report](../tests/ui/css-redesign-v074-results.json), [runner](../tests/ui/css-redesign-v074.cjs) | Tinycss2 and jsdom CSSOM checks of the six active stylesheets, declarations and selected component states. Media conditions are selected explicitly; hover is emulated. This does not measure browser layout. |
| Asset versions | **3 passed, 0 failed** — [report](../tests/ui/asset-versions-results.json), [runner](../tests/ui/asset-versions.cjs) | Native PHP renders the real shell and isolated modified assets to check content-based URLs. It does not test a deployed cache or proxy. |
| Source checks | **9 passed, 0 failed**, including PHP syntax for **170 files** — [report](qa/v0.7.5/source-results.json), [runner](../tools/check_source.py) | PHP/JavaScript syntax, namespace/autoload structure, dependency-lock selection, test-provider separation and public-directory boundaries. These are structural checks, not a complete static security analysis. |
| Upgrade orchestration | **32 passed, 0 failed** — [report](qa/v0.7.5/upgrade-system-results.json), [runner](../tests/upgrade-system.py) | Shell execution with a fake Docker adapter, real native PHP profile/snapshot helpers, copy preservation and failure injection. The mysqldump invocation is mocked; no real backup/restore or native Windows run. |
| Fresh Compose models | **25 passed, 0 failed** — [report](qa/v0.7.5/fresh-compose.json), [runner](../tests/fresh-compose.py) | Official Docker Compose **2.26.1-4** parses actual/merged models without a daemon. Project, volume, network, port, profile and retired-overlay rules. |
| Remote Compose models | **30 passed, 0 failed** — [report](qa/v0.7.5/remote-compose.json), [runner](../tests/remote-compose.py) | The same official daemonless parser checks database/tunnel identity, profile mounts, mail origins, routes and compatibility overlays. No tunnel/account login or remote connection. |
| SMS deployment | **17 passed, 0 failed** — [report](../tests/sms-deployment-v075-results.json), [runner](../tests/sms-deployment-v075.py) | Executed synthetic settings setup and mocked status launchers; official parsing of fresh, remote and LAN models; source assertions for Apache permissions, fresh initialization, updater ordering and Windows safeguards. Each case labels its evidence type. |

### How the counts relate

The 356 service checks comprise **278 maintained checks**, **32 SMS lifecycle checks**, **34 transport checks** and **12 private-settings checks**. The maintained group includes one standalone PHP inventory-filter check.

The frontend runner reports 151 checks because it also invokes that same PHP filter check. Its report therefore identifies **150 actual DOM checks**. The 38 SMS UI checks are a separate suite. CSS, asset, HTTP, deployment and service checks also touch overlapping behavior. **No numerical grand total is claimed across these gates.**

## SMS security regressions exercised

The [SMS lifecycle suite](../tests/SmsVerificationTest.php) and [its fresh report](../tests/sms-verification-v075-results.json) include regressions for two issues found during review:

1. **Phone/account association through public limits.** Tests probe both directions: registration requests influencing recovery, and recovery requests influencing registration. Public responses remain neutral across eligible, unknown, absent, expired, exhausted and aliased cases. Failed public verification does not expose private attempt counts. A denied public request does not supersede a legitimate challenge or reset its failure state. Authenticated recovery-number changes retain useful private error details.
2. **A phone verified by one browser being attached through another browser's email completion.** SMS-backed signup completion must match the original grant/challenge browser context. Employee and first-owner tests assert rejection in another context and transaction rollback of account, link, phone and audit changes. Protection remains when SMS is disabled after the phone proof was attached. A pending employee's phone/password cannot be replaced through a different browser's restarted signup. Email-only registration remains usable across browsers when no SMS proof was attached.

Other lifecycle scenarios cover expiry and single use, committed wrong-attempt budgets across resends, context/purpose/epoch separation, verified-phone uniqueness, active-account checks, unchanged current-password acceptance for existing employees invited as owners, phone-change/password-reset session revocation, queued-delivery cancellation and interrupted-send handling.

The [transport tests](../tests/SemaphoreSmsProviderTest.php) inspect fixed-endpoint HTTPS request options, input normalization, timeout/response bounds, redirect/error rejection, accepted-response shape, no automatic replay and error redaction. They **do not perform a real TLS handshake or contact Semaphore**. The [settings tests](../tests/SmsSettingsTest.php) use synthetic files to check separate settings, unchanged application keys, optional versus explicitly missing files, incomplete profiles failing closed, forbidden unrelated keys and symlink rejection.

## Reproduce the checks

Run from the project root in a development/test checkout. Tests create disposable fixtures and update their result files. Required tools are native PHP 8.4 with the project's extensions, including sodium, Argon2id support and PDO SQLite; Node.js with jsdom 31; Python 3 with tinycss2 for CSS checks; and official Docker Compose v2 for model validation. A Docker daemon and provider credentials are not required for these gates.

Set these paths to your installed development tools. The placeholders are not literal executable paths:

```sh
export ECIPOMS_PHP=/absolute/path/to/php
export ECIPOMS_DOM_MODULES=/absolute/path/to/node_modules
export ECIPOMS_COMPOSE_BIN=/absolute/path/to/docker-compose
```

If using the `docker compose` plugin instead of a standalone binary, leave `ECIPOMS_COMPOSE_BIN` unset. The DOM directory must contain the `jsdom` package. If tinycss2 is outside the normal Python import path, the stylesheet runner supports `ECIPOMS_CSS_PYTHONPATH`.

Native service and HTTP gates:

```sh
python3 docs/qa/v0.7.5/run-services.py --php "$ECIPOMS_PHP"
python3 tests/owner-http-v073.py
python3 tests/sms-http-v075.py
```

The focused SMS suites can also run separately; these are already included in the service runner's count:

```sh
"$ECIPOMS_PHP" tests/SmsVerificationTest.php
"$ECIPOMS_PHP" tests/SemaphoreSmsProviderTest.php
"$ECIPOMS_PHP" tests/SmsSettingsTest.php
```

Frontend and source gates:

```sh
python3 docs/qa/v0.7.5/run-frontend.py --php "$ECIPOMS_PHP" --dom-modules "$ECIPOMS_DOM_MODULES"
node --experimental-vm-modules tests/ui/sms-verification-v075.cjs
node tests/ui/css-redesign-v074.cjs
node tests/ui/asset-versions.cjs
PHP_BINARY="$ECIPOMS_PHP" ECIPOMS_SOURCE_CHECK_OUTPUT=docs/qa/v0.7.5/source-results.json python3 tools/check_source.py
```

Offline deployment gates, matching the recorded shell-only upgrade run:

```sh
ECIPOMS_UPGRADE_MODES=sh ECIPOMS_UPGRADE_QA_REPORT=docs/qa/v0.7.5/upgrade-system-results.json python3 tests/upgrade-system.py
python3 tests/fresh-compose.py > docs/qa/v0.7.5/fresh-compose.json
python3 tests/remote-compose.py > docs/qa/v0.7.5/remote-compose.json
python3 tests/sms-deployment-v075.py
```

The service runner's `--summarize-recorded-run` option only recounts saved logs; it does not execute tests. Its report distinguishes the execution timestamp from a later log recount. Running the default command above performs a fresh execution.

## What remains unverified

No native browser was available for this release. jsdom scenarios do not establish real layout, scrolling, focus rendering, mobile keyboard/autofill behavior, accessibility with assistive technology or device compatibility. **Retained v0.7.4 visual captures and offline previews are historical; they are not new v0.7.5 browser renders or visual evidence for the SMS screens.** See the [historical v0.7.4 record](VERIFICATION_v0.7.4.md) for their original scope.

The following were not exercised: real SMS or SMTP delivery; a provider account purchase, approval or credits; physical handset receipt; real TLS/provider acceptance; native MySQL execution/concurrency; a Docker daemon, image build or running café stack; native macOS or Windows deployment/ACL behavior; public tunnel reachability; and physical GCash scanning, payment confirmation, printers or other hardware.

Provider setup and a deliberate intended-recipient delivery check must occur on the actual host using the business's own account. Database backup/restore and operational checks likewise need the target environment. The linked automated results support the stated code and configuration contracts; they do not claim those external acceptance checks have already happened.
