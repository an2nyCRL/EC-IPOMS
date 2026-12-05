# EC-IPOMS v0.7.6 verification

Executed 4 December 2026. Native service tests use PHP 8.4.28, sodium, Argon2id and disposable PDO SQLite databases or temporary files. All records are synthetic. No messages were sent to real recipients, and no café database, GitHub repository or deployed site was modified.

## Fresh results

| Gate | Passed / failed | Evidence and scope |
| --- | --- | --- |
| Maintained services and email-only retirement | **291 / 0 across 17 suites** | [Report](qa/v0.7.6/service-results.json), [runner](qa/v0.7.6/run-services.py). Includes 278 maintained checks and 13 new retirement checks; exact source/test/log hashes retained. |
| Retirement service behavior | **13 / 0**, included above | [Report](../tests/sms-retirement-service-v076-results.json), [test](../tests/SmsRetirementTest.php). Old provider configuration cannot enable SMS; old routes and transport cannot send or reset accounts; five-minute email flows and owner safeguards remain; populated014 history survives upgrades. |
| Owner HTTP boundary | **10 / 0** | [Report](../tests/owner-http-v073-results.json), [runner](../tests/owner-http-v073.py). Real Kernel/services over loopback HTTP with isolated sessions/SQLite; origin, CSRF, authorization, acceptance, deactivation and last-owner behavior. |
| Maintained interface scenarios | **150 DOM checks / 0** | [Report](qa/v0.7.6/frontend-results.json), [runner](qa/v0.7.6/run-frontend.py). Actual JavaScript in jsdom with synthetic APIs and PHP-generated fixtures. |
| Email-only interface | **15 / 0** | [Report](../tests/ui/email-only-v076-results.json), [runner](../tests/ui/email-only-v076.cjs). Deliberately stale SMS-enabled/required/unavailable metadata cannot introduce a phone/code/proof or same-browser requirement. Email signup/recovery, owner forms and contact fields remain usable. |
| Stylesheet contracts | **15 / 0** | [Report](../tests/ui/css-redesign-v074-results.json). Tinycss2 parsing, CSSOM and selected component states; no rendered browser geometry. |
| Asset versions | **3 / 0** | [Report](../tests/ui/asset-versions-results.json). Native PHP renders the actual shell and changed-asset fixtures. |
| Source structure and syntax | **9 / 0**, including 171 PHP files | [Report](qa/v0.7.6/source-results.json), [runner](../tools/check_source.py). Syntax/autoload/public-directory checks, not a full static security assessment. |
| Upgrade orchestration | **39 / 0** | [Report](../tests/upgrade-system-v076-results.json), [runner](../tests/upgrade-system.py). Executed shell, fake Docker, actual PHP profile/snapshot helpers, preserved-file and failure-injection scenarios. |
| SMS deployment retirement | **16 / 0** | [Report](../tests/sms-retirement-deployment-v076-results.json), [runner](../tests/sms-retirement-v076.py). Inert setup scripts, preserved files, status behavior, actual Compose parsing and labeled source checks. |
| Fresh Compose model | **25 / 0** | [Report](../tests/fresh-compose-v076-results.json), [runner](../tests/fresh-compose.py). Official Docker Compose 2.26.1-4 parser without a daemon. |
| Remote Compose model | **30 / 0** | [Report](../tests/remote-compose-v076-results.json), [runner](../tests/remote-compose.py). Same official parser; preserved database/tunnel/profile identities and correct mail origins. |

The frontend runner reports 151 checks because it repeats the standalone PHP inventory filter already counted in the service group. The DOM count excludes that duplicate. The 13 retirement service cases are included in 291, while the 15 retirement UI cases are separate from 150. Other gates overlap in behavior. No numerical grand total is claimed across all gates.

## Retirement and owner safeguards

The backend account implementation and account UI are restored from the delivered v0.7.4 baseline. Email verification and recovery are active independently of any old SMS setting. An unfinished SMS-era signup can finish through its email link without attaching the old mobile proof. Contact numbers do not become recovery methods.

First-owner completion still requires the configured mailbox. Additional owners require a current owner's invitation. Ordinary employee role editing cannot confer ownership, and the last usable owner is protected. Disabling SMS does not reopen first-owner setup or reset staff credentials.

Upgrade fixtures include an existing SMS worker outside the current Compose model, no previous worker, an already stopped worker, incorrect project/service labels, restart-policy failure, stop failure, and a worker that remains running despite a successful stop response. The updater must stop safely before backup/migration. Native Windows behavior is not inferred from the analogous source assertions.

The immutable migration 014 definitions and existing rows remain. Existing private settings are preserved but not read by the active application. Compatibility providers have no network transport, and old SMS CLI commands exit disabled without opening configuration/database files.

## Reproduce

Run from a development checkout with native PHP 8.4 and the project extensions plus PDO SQLite; Node.js and jsdom 31; Python 3/tinycss2; and Docker Compose v2. Provider credentials and a running Docker engine are not required for these automated gates.

Set the following variables to installed tools:

```sh
export ECIPOMS_PHP=/absolute/path/to/php
export ECIPOMS_DOM_MODULES=/absolute/path/to/node_modules
export ECIPOMS_COMPOSE_BIN=/absolute/path/to/docker-compose
```

Use `PYTHONPATH` if tinycss2 is outside the default Python environment. The DOM directory must contain jsdom. Leave `ECIPOMS_COMPOSE_BIN` unset to use an available `docker compose` plugin.

```sh
python3 docs/qa/v0.7.6/run-services.py --php "$ECIPOMS_PHP"
python3 tests/owner-http-v073.py
python3 docs/qa/v0.7.6/run-frontend.py --php "$ECIPOMS_PHP" --dom-modules "$ECIPOMS_DOM_MODULES"
node --experimental-vm-modules tests/ui/email-only-v076.cjs
node tests/ui/css-redesign-v074.cjs
node tests/ui/asset-versions.cjs
PHP_BINARY="$ECIPOMS_PHP" ECIPOMS_SOURCE_CHECK_OUTPUT=docs/qa/v0.7.6/source-results.json python3 tools/check_source.py
ECIPOMS_UPGRADE_MODES=sh ECIPOMS_UPGRADE_QA_REPORT=tests/upgrade-system-v076-results.json python3 tests/upgrade-system.py
python3 tests/fresh-compose.py > tests/fresh-compose-v076-results.json
python3 tests/remote-compose.py > tests/remote-compose-v076-results.json
```

The deployment-retirement runner also compares seven files with the original v0.7.4 archive. Supply that delivered archive for the same comparison:

```sh
ECIPOMS_V074_ARCHIVE=/absolute/path/to/EC-IPOMS_v0.7.4_Complete.zip python3 tests/sms-retirement-v076.py
```

The release builder records exact runtime hashes, the v0.7.5-to-v0.7.6 source difference, guide-link validation, ZIP CRC and all content checksums separately in `docs/qa/v0.7.6/verification.json` and the packaging receipt. It excludes private/runtime files.

## Remaining external checks

No native browser, device appearance/scroll/focus/autofill, assistive technology, live SMTP inbox, native macOS/Windows execution, Docker engine/image build, target MySQL concurrency, real backup/restore, public tunnel reachability, physical payment or printer was exercised. Old v0.7.4 visual renders remain historical; they are not new browser evidence.

The [teacher checklist](TEACHER_TESTING_v0.7.6.md) is a manual plan to execute on an evaluation installation, not a record of completed grading. The [updated v0.7.6 SDD](academic/EC-IPOMS_SDD_v0.7.6_Revised.docx) is included in this documentation handoff. The separate course RTM/RDM remains pending confirmation and revision. Runtime bytes still match the recorded tests; those tests were not rerun for the document packaging. No teacher acceptance, GitHub publication or verified public URL is claimed by these automated results.
