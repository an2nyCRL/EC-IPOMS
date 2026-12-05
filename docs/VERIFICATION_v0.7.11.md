# Verification — EC-IPOMS v0.7.11

The current acceptance gate passed **195 grouped checks, with zero failures**, against the source included in this release. This release adds explicit teacher accounts and their documentation. It does not claim that the hosting Mac or deployed website has already been updated.

## Results

| Area | Suites | Passed | Failed |
| --- | ---: | ---: | ---: |
| PHP application, roles, owner access, password policy and inventory | 9 | 162 | 0 |
| Teacher-account host launcher | 1 | 22 | 0 |
| Source syntax and structural checks | 1 | 9 | 0 |
| Shell syntax and CLI command discovery | 1 | 2 | 0 |
| **Total** | **12** | **195** | **0** |

Counts represent grouped scenarios/check results, not individual assertions or distinct browser screens. The PHP total includes the 28 new teacher-account scenarios; those are not added a second time to the total. Source checks include syntax validation of 181 PHP files and every public JavaScript module.

The [integration summary](qa/v0.7.11/integration/summary.json) records each result, its log, runtime hashes, executed-test/helper hashes and evidence hashes. Runtime and test sources did not change during the gate. The completed new teacher and launcher suites were accepted only after every source hash in their reports matched the final source. Eight maintained PHP regression suites, source checks and the CLI contracts ran in the final integration gate. The packaged files must still match all recorded hashes.

## New teacher-account coverage

The [28-scenario application report](qa/v0.7.11/teacher-accounts-results.json) exercises the actual PHP application, normal POST login, Kernel route dispatch, local CLI and operation services using disposable SQLite databases.

| Area | Verified behavior |
| --- | --- |
| All six credentials | Each published username/password signs in normally and returns the expected role and capabilities. Passwords meet the 6–15-character policy and are stored as hashes. |
| Owner and Lead Operator | Both reach their operational reports; staff and owner administration retain their normal owner restrictions. |
| Cashier | Creates and pays a table order with named attribution; inventory and management reports remain unavailable. |
| Kitchen Staff | Prepares actual paid work; financial fields and cashier actions remain unavailable. |
| Inventory Staff | Creates, edits, receives and uses stock with the signed-in identity; sales and account administration remain unavailable. |
| Inventory Viewer | Reads the shared sample stock and inventory report; attempted inventory changes are refused. |
| Explicit preparation | Local confirmation is required. Normal sign-in and public reads do not create the roster. No session, PIN, outgoing email or registration link is created by preparation. |
| Environment and owner prerequisites | Production configuration, non-demo saved billing, an empty installation and unusable existing owners are refused without creating accounts. |
| Collisions and rollback | Existing usernames/emails and outstanding personal registrations are preserved. A simulated failure rolls back the entire creation and audit operation. |
| Repeated setup | Changed passwords, profile edits, roles and inactive status are retained. Replay reports current state without printing passwords. |
| Persistent identity restriction | Renaming a teacher account or changing its email, password or role does not bypass the restriction tied to its original staff ID. |
| Sessions and PINs | Password sign-in, active sessions, existing POS sessions and new PIN unlocks refuse teacher identities after the supported demo configuration ends. |
| Disable and history | Only the tracked teacher identities are deactivated and revoked. Existing non-teacher accounts and business history remain. Repeated disable/setup does not reactivate them. |
| Owner safeguards | Another usable non-teacher owner must remain before disabling the roster. An inaccessible teacher owner cannot satisfy last-owner protection. |
| Owner invitations | Invitations involving an inaccessible teacher inviter or existing teacher recipient cannot be used; app-side list status reflects the restriction. |
| Saved roster integrity | Malformed or redirected roster data and altered creation evidence fail closed without changing identities or history. |
| Existing and genuine owner workflows | The original enabled `demoowner` and its private credential file remain intact. Its legacy bootstrap state remains intact. Genuine first-owner registration and ordinary employee verification work independently. |
| Actual command and concurrency | CLI create, replay and disable execute successfully. Two concurrent PHP processes create one six-account roster and one persistent marker. |

The last concurrency case uses SQLite and actual concurrent PHP processes. It is not a MySQL contention or load test.

## Host launcher coverage

The [22-scenario launcher report](qa/v0.7.11/teacher-launcher-results.json) runs the real shell script against simulated Docker discovery and command results. Owner-demo profiles are created and validated through the real PHP profile code.

The scenarios check current LAN and saved remote targets, default/named owner demos, strict option handling, exact app selection, release matching, missing/stopped/ambiguous apps, absent database volumes, linked or mismatched profiles, failed setup/disable propagation, and preservation of the existing café when another demo is selected. The launcher does not start, stop, rebuild or replace services. Incorrect state is refused before account preparation.

The shipped Compose mounts and existing MySQL grant template were also reviewed. The launcher uses the existing `/run/ecipoms/app.env` mount, and the app's existing grants cover all setup, audit, roster and revocation operations. No schema or privilege expansion is required. This is source verification, not inspection of the live database's grants.

The mail worker and its existing static invitation-validation path remain unchanged. App-side invitation inspection and acceptance apply teacher-account eligibility checks. A previously queued invitation may still be delivered after a mode change; an inaccessible teacher inviter/recipient cannot use it to gain owner access.

## Retained behavior and source comparison

The [runtime delta](qa/v0.7.11/runtime-delta.json) compares this release with the delivered v0.7.10 source:

| Comparison | Count |
| --- | ---: |
| v0.7.10 runtime files | 205 |
| v0.7.11 runtime files | 209 |
| Existing files changed | 6 |
| Files added | 4 |
| Existing files byte-identical | 199 |
| Files removed | 0 |

Changed files are `VERSION`, `Gate.php`, `Identity.php`, `OwnerAccess.php`, `bin/console.php` and `composer.json`. Added files are `ClassroomAccess.php`, `ClassroomAccounts.php`, `database/teacher_accounts.json` and `setup-teacher-accounts.sh`.

All frontend files, stylesheets, schema migrations, sample inventory data and existing updater scripts remain byte-identical to v0.7.10. The stock-search focus fix and automatic sample behavior are retained. The automatic-inventory regression suite passed all 12 scenarios. Earlier rendered/DOM evidence keeps its original version and scope; no new visual or native-device review is claimed for this account-only change.

The supplied payment QR and the corrected course SDD are unchanged and checked by SHA-256 during packaging. The SDD's supplied format and clickable Table of Contents remain intact. The teacher-account change is documented in [the separate SDD note](SDD_CHANGE_NOTE_v0.7.11.md).

## Documentation and package checks

The repository README and [teacher account guide](TEACHER_ACCOUNTS_v0.7.11.md) contain the exact six fixture usernames and initial passwords. Current guides explain explicit setup, actual role scope, changed passwords, ordinary account registration, the legacy-owner prerequisite and the separate first-owner demo. The update and Terminal Git instructions retain the user's existing installation directory and manual-upload workflow.

The packager requires every current guide, checks their relative links and code fences, checks credential-table parity, and refuses private runtime paths. The complete ZIP excludes `.env`, runtime storage, host dependencies and Git metadata. It contains the deliberately public teacher fixture passwords; it does not contain the existing owner's private password or host configuration.

The completed archive is checked for CRC errors, exact byte equality with the accepted source and every recorded file checksum. `source-manifest.json`, `MANIFEST.sha256`, the [packaging checks](qa/v0.7.11/packaging-checks.json), [verification summary](qa/v0.7.11/verification.json) and the separate ZIP receipt record those checks.

## Reproduce the acceptance gate

For maintainers with PHP 8.4 and the project extensions including PDO SQLite, Python 3 and Node available:

```sh
python3 tools/verify_release_v0711.py --php "$(command -v php)"
```

The gate uses disposable data and preserves historical JSON evidence. It writes fresh logs and results under `docs/qa/v0.7.11`. The optional `--reuse-focused` switch accepts the two completed focused reports only when their recorded source hashes still match. Normal host installation does not require running this developer gate.

## What still happens on the hosting Mac

Apply [the update instructions](../UPDATING_v0.7.11.md), then run `sh setup-teacher-accounts.sh` from the existing installation. A successful initial run reports `status: created` and the six credentials. The role logins become usable on that installation at that point.

On the actual host, confirm each account can sign in and reaches its expected workspace, compare the shared Sample stock using inventory-capable roles, and complete the classroom order/kitchen exercise. Use a real-mailbox account for email registration and recovery. Use the separate owner demo after genuine first-owner registration for owner-administration exercises when an older showcase requests that prerequisite.

No live-host, real Docker/MySQL, native browser, physical tablet, SMTP inbox, actual payment, GitHub upload or deployment operation was executed by this work. Those boundaries are recorded so that automated application checks are not mistaken for a completed live-site acceptance test.
