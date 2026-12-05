# EC-IPOMS v0.7.3 verification

The current acceptance gates passed on the final v0.7.3 sources. These checks use synthetic data and disposable environments. The existing café installation, owner account, database and private host configuration were not accessed or reset.

## Executed checks

| Area | Passing checks | What was exercised |
| --- | ---: | --- |
| PHP/service acceptance | 285 across 17 suites | Actual application services with native PHP, PDO SQLite and synthetic café/account records; includes an upgrade from a database seeded by the untouched v0.6.3 source. |
| Interface interactions | 150 across 8 suites | Actual JavaScript modules in jsdom with synthetic API responses and PHP-generated fixtures. The runner reports 151 checks because one PHP inventory filter check is also included; it is excluded from this DOM count. |
| Owner HTTP boundary | 10 | Actual Kernel and services through a loopback PHP HTTP server; isolated cookie/session files and SQLite data. |
| Isolated demo launchers | 11 | Real POSIX shell launchers with a mocked Docker CLI, native configuration helpers and failure/collision scenarios. |
| Existing updater orchestration | 32 | Real shell orchestration and private-profile helpers with mocked Docker and mysqldump; retained database/tunnel identities and failure handling. |
| Source structure/syntax | 9 | 161 PHP files, all public JavaScript modules, namespace/autoload mapping and deployment/test-provider boundaries. |
| Shell syntax | 15 files | `sh -n` on root and deployment shell files. |
| Report CSV | 2 | Full rows/sections, units, metadata and spreadsheet formula-injection handling. |

These are named scenario checks, not a count of individual assertions. Older versioned reports retained in the source archive are historical evidence and are not added to these totals.

## Owner lifecycle and security coverage

The 285 service checks include **34 owner lifecycle scenarios**, **8 owner activity/report scenarios** and **8 first-owner demo/profile scenarios**.

The owner lifecycle suite covers an existing single owner inviting a successor, new-account acceptance, existing-employee current-password proof, identity/password/contact retention, expired/used/revoked/superseded links, stale versions, unavailable recipients, invalidated inviter access, and rejection of a mailbox claimed after a new-person invitation was issued. It checks rollback after an injected failure and preservation of historical accounts, proposals and the sealed first-owner state.

Two actual PHP processes attempted concurrent owner self-removal against one disposable SQLite database; exactly one usable owner remained. A separate driver trace retains the original MySQL-shaped SQL and transaction boundaries. It checks the shared state lock before staff/session/device mutations across twelve targeted account, identity and terminal paths. The active login path already used that ordering; related account and terminal paths were normalized after independent review found an inversion.

This establishes SQLite behavior and the intended targeted SQL order. It does **not** establish live MySQL locking behavior or claim that unrelated operational modules can never deadlock. No general retry mechanism was added around business operations or external effects.

The HTTP suite checks anonymous and Lead access rejection, exact Origin and CSRF enforcement, non-mutating GET/unsupported methods, invitation inspection without consumption, valid acceptance and replay rejection, session revocation on deactivation, self-demotion sign-out and the last-owner safeguard. Test setup only substitutes a disposable database, clock/factor fixtures and isolated PHP session storage; the HTTP routing and owner services are the application implementation.

The report suite verifies executor and inviter attribution, owner-only access-event visibility, private-field redaction, retained identity and saved snapshots, and denial to stale or unprivileged sessions. No redundant report category was added.

## UI scope

The new owner interface contributes **24 focused DOM scenarios**. They cover Employees/Owners sections, recipient branches, role restrictions, reason and acknowledgement fields, loading locks, focus, labels, duplicate IDs and ARIA targets, draft retention, password reauthentication, stale-record review, invitation cooldowns, revocation, invalidated invitations, failures after a successful save, and self-change sign-out.

Existing maintained interaction suites for login/account pages, inventory, reports, ordering, table service, kitchen, Unli portions, discounts and closing also passed. The JavaScript and stylesheet source hashes are recorded with the current results.

DOM tests do not render fonts or responsive layouts as a real browser does. Actual browser appearance, touch targets, email-client opening behavior and physical laptop/tablet/phone acceptance were not verified here. No substitute browser route was used after the previously unavailable preview environment.

## Demo and update isolation

The separate demo starts from no accounts. Native tests perform actual first-owner registration, email-link completion and subsequent account sign-in using a test-only private mail sink. Released launchers require SMTP settings; there is no silent file-sink fallback.

Launcher scenarios verify independent keys, profiles, project/resource names, database/runtime/mail volumes, localhost binding, build-context exclusions, named runs, refusal to overwrite existing profiles/resources, preservation of synthetic existing café files, missing-database refusal, inherited Compose-variable handling, quoted arguments, and interrupted setup. No real email was sent during verification.

Source preservation checks establish:

- All **26 existing database/schema files** remain byte-identical to the v0.7.2 release; migration 013 is additive.
- The **12 existing host setup/start/stop/update entry points** remain byte-identical; the demo adds separate scripts.
- The supplied receiving QR is unchanged, with SHA-256 `d626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f`.
- Current release/cache identifiers are v0.7.3. The complete archive excludes actual environment files, private/runtime storage, installed dependencies and Git metadata.

The complete ZIP has content manifests and a runtime-source fingerprint. Packaging compares current sources to the service, frontend and HTTP evidence, checks ZIP integrity, checks every archived byte against source, and verifies the manifests and original QR bytes.

## Reproduce the main gates

Use PHP 8.4 with PDO SQLite and sodium. Frontend scenarios require Node with VM module support and an installed `jsdom` module. Supply your own paths; the untouched v0.6.3 source is used only for the disposable upgrade rehearsal.

```sh
python3 docs/qa/v0.7.3/run-services.py \
  --php /path/to/php \
  --baseline /path/to/untouched-v0.6.3

python3 docs/qa/v0.7.3/run-frontend.py \
  --php /path/to/php \
  --dom-modules /path/to/node_modules

ECIPOMS_PHP=/path/to/php python3 tests/owner-http-v073.py
ECIPOMS_PHP=/path/to/php python3 tests/owner-demo-launchers-v073.py

ECIPOMS_PHP=/path/to/php ECIPOMS_UPGRADE_MODES=sh \
  ECIPOMS_UPGRADE_QA_REPORT=docs/qa/v0.7.3/upgrade-orchestration.json \
  python3 tests/upgrade-system.py

PHP_BINARY=/path/to/php \
  ECIPOMS_SOURCE_CHECK_OUTPUT=docs/qa/v0.7.3/source-results.json \
  python3 tools/check_source.py

node tests/reports-v064-ui.mjs
```

Machine-readable summaries are in [verification.json](qa/v0.7.3/verification.json), [service results](qa/v0.7.3/service-results.json), [frontend results](qa/v0.7.3/frontend-results.json), [HTTP results](../tests/owner-http-v073-results.json), [demo launcher results](../tests/owner-demo-launchers-v073-results.json), [upgrade results](qa/v0.7.3/upgrade-orchestration.json), and [source-preservation contracts](qa/v0.7.3/final-contracts.json).

## Remaining target-host acceptance and product limits

Actual Docker builds/startup, a live MySQL server, SMTP delivery, macOS execution, Windows PowerShell execution, Tailscale reachability, QR scanning and database restore were not performed here. Follow the update/demo guides and rehearse the real homepage/email-link flow on the hosting Mac before the presentation. Separately restricted database principals need the v0.7.3 grant additions; a schema migration alone does not grant access.

The release supports several owners of one café. Organization/branch data isolation, mandatory owner MFA and independent two-person authorization for owner changes remain future work. Owner and invitation lists each show at most 100 records with totals/truncation notices; the current interface does not offer full-history pagination for those lists. Historical owner actions remain in the activity/audit data.

Prior historical suites are not all current acceptance gates. In particular, the earlier v0.6.2 inventory-suite result and the legacy export-fixture incompatibility are not claimed as resolved or newly passing by this release. The current maintained suites and their precise scope are the evidence above.
