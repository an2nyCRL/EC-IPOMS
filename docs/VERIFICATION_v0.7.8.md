# Verification — EC-IPOMS v0.7.8

Review date: **5 December 2026**, Asia/Manila.

The final integration run passed against the exact runtime source in this release. It was run after all production and test edits were frozen. No runtime file changed during the run.

## Executed final gate

| Gate | Passed | Failed | Scope |
| --- | ---: | ---: | --- |
| Current Composer service list, 20 suites | 319 | 0 | Actual PHP services, isolated test data and native PDO SQLite. |
| Maintained application UI, 9 suites | 164 | 0 | Actual JavaScript modules in jsdom, excluding one duplicate PHP filter case. |
| New v0.7.8 UI, 6 suites | 45 | 0 | Password/account fields, transaction recovery, operational states and responsive semantics. |
| Six combined stylesheets | 15 | 0 | 1,228 parsed rules / 3,857 declarations, CSSOM and state contracts. |
| Content-based asset versions | 3 | 0 | Actual PHP shell output and changed-file cache keys. |
| Source structure and syntax | 9 | 0 | 175 PHP files, every public JavaScript module, namespace and public-directory checks. |

The behavioral total is **319 service + 209 DOM checks**. The maintained UI runner reports 165 because it also invokes one PHP inventory-filter case already counted in the service list; this document subtracts that duplication. CSS, asset, syntax and control-inventory measurements are listed separately, not presented as additional unique user workflows.

The control inventory passed across **104 captured states** / 103 unique role-view combinations. It inspected **2,660 button instances, 361 fields and 117 enumeration instances**, and executed **129 synthetic interactions**. An inspected control instance is not the same as an independently clicked live button. Error, review and failure counts were all zero in that inventory. The six operational role scopes and account/legacy restrictions are represented by fixtures.

Evidence: [final integration summary](qa/v0.7.8/integration/summary-all.json), with logs and fresh result artifacts in the same directory. Historical result JSON was restored after fresh evidence was copied; older release results are not relabeled as current.

## Focused new cases

| Suite | Passed | Main coverage |
| --- | ---: | --- |
| `tests/password-policy-v078.php` | 12 | New-password boundaries across five account flows, legacy credentials, normalization, blocklist failures and generated credentials. |
| `tests/account-fields-v078.php` | 8 | Character/byte parity, Unicode text, contacts, owner reasons, encryption/privacy and stale authority. |
| `tests/operations-v078.php` | 8 | Actual activity events, permissions/privacy, expiry boundaries and owner role labels. |
| `tests/ui/password-policy-v078.cjs` | 10 | Browser/server policy messages, normalized matching, reveal controls and submission. |
| `tests/ui/account-fields-v078.cjs` | 8 | Character limits, preserved drafts, trimmed phones and stale/link failure handling. |
| `tests/ui/operations-v078.cjs` | 4 | QR post-save recovery and report labels. |
| `tests/ui/operations-second-pass-v078.cjs` | 7 | Fresh batch quantities, years, viewer copy, table busy state and committed/replayed releases. |
| `tests/ui/responsive-review-v078.cjs` | 9 | Cart/nav breakpoints, focus, table filters, date/label consistency and action semantics. |
| `tests/ui/transaction-review-v078.cjs` | 7 | Saved-payment/order recovery, retry-key protection, access/view epochs and quantity boundaries. |

These rows are included in the final gate totals above; do not add them a second time. Before-fix reproductions are retained beside the individual review notes where available.

## Live browser scope

The existing Business Owner signed in through the secure browser authentication flow. All 15 main operational/settings sections were opened in native desktop Chrome. Selected forms, lists, report output, paid-order details, owner safeguards, the supplied QR and an unsaved flavor selection were inspected. The unsaved cart was cleared. See [live review](qa/v0.7.8/live-review.json) and [audit](AUDIT_v0.7.8.md).

The observed seven asset hashes match **v0.7.6 frontend files**. This confirms the deployed browser code was older; it does not independently prove the live backend version. The v0.7.8 source was not deployed by this review, and its native phone/tablet rendering remains a host acceptance check. The cloud session ended on Overview for review.

No live financial, inventory, owner/employee, supplier, menu or dining mutation was submitted. Normal sign-in may create session/audit records. No live mail was sent, password changed, funds moved, GitHub connector used or remote commit pushed.

## Preserved files and source identity

- Runtime file count: **202**; **18 existing runtime files changed**, **1 added**, **183 unchanged** against the v0.7.7 source manifest; none removed.
- Added application helper: `app/Security/AccountText.php`.
- No new or modified schema migrations.
- Supplied receiving QR SHA-256: `d626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f`.
- Preserved course SDD SHA-256: `61427cec77f19e91a6b4617a93f86fc89b8c128ca0d1ea62dcf562ef137e56d6`.
- Runtime source fingerprint: `f1b1f89bd97e7c84c75e16eab585cb45ec0e33a15def63797b9d6f149e570819`.

The password range and account/report behavior are real backend changes. This is not a presentation-only update. The preserved SDD has its original corrected contents format and is accompanied by a current [change note](SDD_CHANGE_NOTE_v0.7.8.md).

The archive builder rechecks the integration source hashes, required guides, relative links, database migration preservation, QR and SDD digests. It verifies every ZIP entry against source bytes, archive CRCs and all checksum-manifest entries. The adjacent archive receipt records the finished ZIP's SHA-256 and byte size.

## Repeat the integrated checks

Use PHP 8.4 with the required extensions, Node.js with the existing jsdom dependency, and Python with tinycss2:

```sh
python tools/verify_release_v078.py \
  --php /absolute/path/to/php \
  --dom-modules /absolute/path/to/node_modules \
  --css-pythonpath /optional/path/to/python/dependencies
```

Omit `--css-pythonpath` if tinycss2 is already available to Python. The runner does not use real credentials or the deployed site. It preserves historical JSON outputs and writes current evidence under `docs/qa/v0.7.8/integration`.

The release can then be archived with:

```sh
python tools/package_release_v078.py --output /absolute/path/outside/project/EC-IPOMS_v0.7.8_Complete.zip
```

## Remaining acceptance checks

The completed gates do not certify every possible input or state. Target-host Docker/MySQL startup and backup/restore, concurrent MySQL writers, real email inbox delivery, native phone/tablet/zoom behavior, assistive technology, physical printing and a phone scan of the receiving QR remain environment checks. No payment-provider integration or automatic settlement confirmation is claimed.

The live example owner mailbox and incomplete stock batch details must be replaced or completed through the normal business workflows before testing those real-world operations. Keep existing data and use a separate evaluation installation for disruptive tests. Follow [the update guide](../UPDATING_v0.7.8.md) for host acceptance.
