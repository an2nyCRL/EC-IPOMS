# Operational review — EC-IPOMS 0.7.8

Review date: 5 December 2026, Asia/Manila.

## Findings fixed

| Finding | Reproduction and effect | Correction |
| --- | --- | --- |
| Staff activity omitted purchase and menu work | Save, submit, approve, place and receive a purchase order. The audit ledger contains `purchasing.*` events, but the report filtered older, different prefixes. Current catalog, flavor and category events were also missing. | Include the event names emitted by current services, retain historical prefixes, and use readable action labels. Purchase request reference, estimated amount and delivery ID appear when recorded. The employee filter still selects the actual executor. |
| Owner payment configuration actions were absent | Save or remove the payment QR, then generate Staff activity as an owner. The saved audit events did not appear. | Include payment QR and receipt-setting actions in the owner report scope. Lead reports do not gain this owner configuration history. The report continues to exclude raw settings, account secrets, contact details and QR image bytes. |
| Dining activity omitted individual completion and expiry | Hand over the first serving to two named diners; finish one diner and let the other's timer expire. The dining report omitted the individual end events. | Include diner operations in the existing Kitchen and service activity section. A manual completion identifies its staff executor; timer expiry identifies System. Diner display names remain excluded. |
| Seven-day expiry warning used two calendar zones | At 00:00–07:59 Manila, receive stock expiring exactly seven Manila calendar days later. The UI business date used Manila while the summary cutoff used UTC, so this stock was missing from `expiring_stock`. | Calculate the cutoff from the Manila calendar date. Today, day 7 and day 8 retain the correct warning boundaries; the next Manila date moves those boundaries consistently. Stock quantities and usage eligibility are unchanged. |
| QR save/removal became misleading after a failed refresh | A QR save or removal succeeds, then loading the updated settings returns HTTP 503. The old form remained editable, the old QR remained visible, and another save used the previous record version. | State that the changes were saved, hide the obsolete QR, lock the old edit controls, and provide **Reload saved QR**. Retrying performs only the read and does not repeat the mutation. |
| Card report label differed from checkout | A saved card payment displayed `card` in report cells while checkout uses **Card**. | Display **Card** on screen while preserving the stored `card` value in CSV exports. |
| Staff selector called Business Owners System Administrators | Report options read only the legacy role name even when `staff.is_owner=1`. | Use the canonical **Business Owner** label for actual owner rows. Preserve the stored role label for non-owner records, including legacy System Administrators. This changes display only, not authority. |
| Batch waste used an old batch balance after loading fresh stock | Open Batches & expiry, let another operator reduce a batch, then choose Record waste. The dialog refreshed physical stock to 2 pieces but still showed the selected batch as 12 pieces and validated against 12. | Resolve the selected batch again from the fresh remaining-stock response. If it is no longer present, require a refresh rather than presenting the old balance. Quantity validation uses the refreshed batch. |
| Inventory timestamps omitted the year | Usage/count/movement and purchase-activity entries on the same month/day in different years looked identical. | Include the year in Manila timestamps throughout inventory history. |
| Read-only empty states instructed viewers to add records | Empty stock, supplier and purchasing screens told an Inventory Viewer to add records, although that role correctly had no write buttons. | Empty messages direct additions to inventory staff or a manager. Write permissions remain unchanged. |
| Table filtering restored an enabled serving button during a pending write | Start Confirm served, then filter tables before the response arrives. Re-rendering created another enabled button with the same version. | Keep table controls disabled and the region busy until the action finishes. The event handler also guards against duplicate requests while pending. |
| Successful table operations could look unsuccessful after a failed refresh | Confirm served or Release table succeeds, then reloading the table list fails. The old ready/occupied state remained and the release dialog treated the refresh failure as a failed save. | Render the acknowledged operation, show a refresh warning, and close a successfully submitted release dialog. Replaying a previously released visit shows **Refresh needed** instead of claiming that a potentially reused table is available. |

## Files changed

- `app/Modules/InventoryLots.php`
- `app/Modules/OperationalReports.php`
- `public/assets/payment-qr-v064.js`
- `public/assets/reports-v064.js`
- `public/assets/inventory-v064.js`
- `public/assets/service-v064.js`

No schema migration or existing-record rewrite is required by these operational changes. The supplied receiving QR image is unchanged.

## Validation

All tests use disposable synthetic data. The new service checks execute the real PHP application services with PDO SQLite. The new UI checks execute the actual application modules in jsdom with synthetic HTTP responses.

| Suite | Passed | Failed | Evidence |
| --- | ---: | ---: | --- |
| New operational service cases | 8 | 0 | `operations-php-results.json` |
| New QR and report UI cases | 4 | 0 | `operations-dom-results.json` |
| Second-pass inventory and table UI cases | 7 | 0 | `operations-second-pass-results.json` |
| Maintained reports service cases | 15 | 0 | `reports-v064-regression-results.json` |
| Maintained inventory/purchasing service cases | 13 | 0 | `inventory-v064-regression-results.json` |
| Maintained table/kitchen/QR service cases | 12 | 0 | `table-service-v070-regression-results.json` |
| Maintained Unli serving/continuity cases | 19 | 0 | `unli-portions-v072-regression-results.json` |
| Maintained inventory/reports UI cases, first suite | 13 | 0 | `inventory-reports-v071-regression-results.json` |
| Maintained inventory/reports UI cases, second suite | 13 | 0 | `inventory-reports-v072-regression-results.json` |
| Maintained workspace/table/flavor UI cases | 27 | 0 | `workspace-ux-v072-regression-results.json` |
| **Total** | **131** | **0** | |

The seven new PHP cases failed before the operational fixes. Both QR refresh cases failed before the QR fix. The reproduction evidence is retained separately as `operations-php-before.json` and `operations-qr-before.json`. The Card label was already fixed when the QR reproduction suite was run, so its passing baseline result is not evidence of a pre-fix Card test.

The second pass reproduced three inventory defects and the pending-table-write defect before editing those modules (`operations-second-pass-before.json`). A further reproduction captured both table post-commit refresh failures (`operations-table-before.json`). The final seventh case guards the replayed-old-visit edge introduced by handling confirmed local state; it is an explicit regression guard, not a claim of another pre-existing defect.

The owner's legacy role-label mismatch was separately reproduced before its fix (`operations-owner-label-before.json`). The current PHP and DOM suites exercise the corrected options response and the visible Staff member selector, including preservation of non-owner role labels.

The maintained Unli checks confirm that first servings still require two distinct flavors per diner, with three pieces per flavor; payment replay does not queue a second serving. Table/service checks retain guards against unpaid orders, unfinished food, wrong-role kitchen actions and stale table visits. Existing inventory/reports UI checks retain drafts, restore readable failures and preserve employee-filter semantics.

Historical test-result files were preserved. New evidence and source hashes are under this 0.7.8 directory.

`operations-coverage-matrix.md` identifies which modules received direct or focused source inspection, which were exercised indirectly by service tests, and which remain outside this operational sub-review.

## Practical limits

These operational tests do not establish native browser layout quality, MySQL concurrency, real email delivery, supplier delivery or receipt of funds from a QR scan. Source inspection covered inventory, reports, table/kitchen service and QR controls, including labels, disabled states, expiry policy, role gates and mutation/refresh behavior. It is not a claim that every possible data combination or every live account has been exercised. Live browser observations and other agents' authentication findings belong to the separate release review.

## Re-run the new cases

From the project directory, using a PHP runtime with the application's required extensions:

```sh
php tests/operations-v078.php
```

For the UI suite, provide jsdom through `ECIPOMS_DOM_MODULES`, and set `ECIPOMS_PHP` if PHP is not on the normal executable path:

```sh
node --experimental-vm-modules tests/ui/operations-v078.cjs
node --experimental-vm-modules tests/ui/operations-second-pass-v078.cjs
```

The scripts write current evidence to `docs/qa/v0.7.8` by default.
