# EC-IPOMS v0.7.2 — verification record

Recorded on **25 November 2026, Asia/Manila**. The maintained acceptance checks passed against the release source. This record separates service/DOM execution and source review from rendered-browser and target-host validation.

## Final acceptance results

| Check | Result | Evidence and scope |
| --- | --- | --- |
| PHP services | **235 passed, 0 failed**, 14 suites | Actual application services with PHP 8.4.27 and native PDO SQLite fixtures; includes upgrade from untouched v0.6.3. |
| Frontend interaction checks | **126 passed, 0 failed**, 7 suites | Actual JavaScript modules and fresh synthetic PHP responses in jsdom. Includes one report/CSV formatting case; excludes the one PHP expiry check duplicated in the inventory runner. |
| Control inventory | **104 mounted states**, no audit errors or execution failures | All 44 available role-navigation views across six roles, plus owner subviews/dialogs/report types and public account flows. |
| Shell updater orchestration | **32 passed, 0 failed** | Actual shell and PHP helpers, mocked Docker/mysqldump, saved-profile fixtures and injected failures. |
| Separate CSV export checks | **2 passed, 0 failed** | Complete rows and sections, historical/current stock labels, quantity units, generator/filter attribution and formula-injection handling. |
| Source gate | **9 passed, 0 failed** | PHP syntax for 152 files, public JavaScript syntax and structural contracts. |
| Shell syntax | **11 files passed** | `sh -n` for every included shell script. |
| Static module imports | **6 of 6 use v0.7.2** | Five imports from app.js and the new picker import from service-v064.js. Top-level shell asset URLs remain content-hashed. |
| Database source preservation | **26 of 26 database files byte-identical to v0.7.1** | Includes existing migrations and supplied catalog data; no migration after 012. |
| Supplied QR image | **Exact attachment retained** | Byte equality and SHA-256 checked; previous local payload-decoding evidence retained. |

The seven frontend suites report 127 successful cases in total, but one is the native PHP expiry-review regression also counted in the 235 service checks. It is counted once here, leaving 126 frontend cases. Control-inventory counts describe inspected instances and mounted states, not additional unique end-to-end scenarios.

### Service breakdown

| Suite | Passed |
| --- | ---: |
| Staff access | 32 |
| Installer/mail-worker access | 9 |
| Current inventory | 13 |
| Reports | 15 |
| Table service | 12 |
| Role boundaries | 15 |
| Upgrade from untouched v0.6.3 | 7 |
| Compatible inventory v0.6.0 regression | 24 |
| Saved remote configuration | 58 |
| Payment QR | 13 |
| Three-piece Unli portions | 19 |
| Cashier discount-review access | 11 |
| Current closing-preview state | 6 |
| Expiry-review filter | 1 |
| **Total** | **235** |

The service collector records exact commands, timestamps, native capabilities, per-suite output and structured results. All 127 recorded current-source digests and 67 untouched-baseline digests remained unchanged during that run. The baseline has no VERSION file; its optional version metadata is null. A preliminary collector attempt had a metadata-read error after successful tests; the corrected sequential collection completed and is the final evidence.

### Frontend breakdown

| Runner | Passed |
| --- | ---: |
| frontend-contracts-v070 | 19 |
| auth-ux-v071 | 16 |
| inventory-reports-v071 | 13 |
| workspace-ux-v071 | 26 |
| auth-ux-v072 | 13 |
| inventory-reports-v072 | 12 frontend + 1 separately counted PHP |
| workspace-ux-v072 | 27 |

The final runs occurred after the shared-module cache update and final focus fix. The QA manifest records source digests and the package integrity checks compare them with the delivered files.

## Control inventory and review scope

The control inventory records **104 mounted states, 103 unique role/view names, 2,649 button instances, 361 field instances, 117 select/datalist instances and 129 navigation/filter/dialog interactions**. Repeated navigation and repeated buttons are counted as instances, not unique features.

The audit found no unnamed active buttons or fields, missing handlers for rendered actions, duplicate IDs or option values, broken active ARIA references, unexpected mutation requests, runtime errors or execution failures in those states. It also stores each role's navigation, displayed option values and known fixture limitations. Closed dialogs are outside the active accessibility surface and are not treated as exposed ARIA references.

The audit opens the available pages and selected subviews/forms; it does not submit every possible mutation or cover every combination of data, role and failure state. The selected fixture lacks a currently actionable named-diner/refill action and decision-ready approval/payment-correction records. Those branches have separate focused service/DOM checks or source review, as documented in [UI_UX_REVIEW_v0.7.2.md](UI_UX_REVIEW_v0.7.2.md). No statement that every pixel or every possible button state was verified is made.

## Preserved payment image

`config/payment-qr/eclissi-receive-money.webp` remains **61,858 bytes**, **497 × 493 pixels**, with SHA-256:

```text
d626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f
```

This release directly rechecks equality with the supplied attachment. The retained v0.7.1 evidence contains the local payload decode/checksum. Neither result establishes live receiving-account acceptance, camera scanning or payment settlement. Saved owner overrides/removal still take precedence over the supplied default.

## Evidence and reproduction

Current evidence:

- `docs/qa/v0.7.2/verification.json`: current acceptance index, scope and runtime fingerprint.
- `docs/qa/v0.7.2/service-results.json`, `service-logs/`, `run-services.py`: sequential native service run and reproduction helper.
- `docs/qa/v0.7.2/frontend-results.json` and suite logs: final frontend executions and source hashes.
- `tests/control-inventory-v072-results.json`: machine-readable screen/control inventory and limitations.
- `docs/qa/v0.7.2/upgrade-orchestration.json`: actual shell updater orchestration with mocked external processes.
- `docs/qa/v0.7.2/csv-results.json`, `final-contracts.json`, `packaging-checks.json` and `tests/source-v072-results.json`: export, cache, source-preservation and integrity evidence.

See [TESTING.md](TESTING.md) for commands and environment requirements. Never use live café data for fixture runners.

## Limits and historical tests

No rendered-browser pass was available. Earlier attempts found no usable local Chromium executable; the supported cloud browser could not reach the local preview, and further error-page observation was policy-blocked. That route was stopped, and no alternate browser workaround was used. The current review uses source inspection, actual-module DOM execution and service fixtures.

The following remain unverified here: target macOS/Windows execution, real Docker builds/startup, concurrent MySQL behavior, live authenticated browser HTTP sessions, physical tablet/touch/keyboard behavior, print/PDF pagination, live SMTP inbox delivery, external Tailscale Funnel reachability, camera scanning, merchant receipt verification and database restoration. PHP's PDO MySQL extension is present but no MySQL server was exercised; the PHP ZIP extension is unavailable.

Historical reports remain labeled by their original version. The old inventory-v062 suite previously had 16/24 compatible expectations and is not counted in current acceptance. Its obsolete assumptions are explained in TESTING.md. The historical `tests/ui/export-fixture.php` was attempted during this revision and fails in its old catalog setup by attempting receipt against item ID 0, before reaching the flavor/rendering flow. It is separate from the passing maintained DOM fixture and CSV runner and is not marked as passing.

Follow the after-update checks in [UPDATING_v0.7.2.md](../UPDATING_v0.7.2.md) and the device checklist in the UI/UX review before returning the café installation to routine use.
