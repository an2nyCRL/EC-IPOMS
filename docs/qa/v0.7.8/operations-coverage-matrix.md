# Operational audit coverage — 0.7.8

Date: 5 December 2026, Asia/Manila. This matrix covers this operational review only. Authentication, shared application code, deployment and live-browser work have separate reviewers and evidence. It does not describe an audit of the installed live application's accounts.

## What the coverage terms mean

- **Direct source review:** the operational module's implementation was read, with attention to inputs, state changes, permissions, displayed data or reporting.
- **Focused source review:** particular functions or interactions were read; this is not a whole-file audit.
- **Regression execution:** actual application services or actual JS modules ran against disposable fixtures. Test names and results define the exercised cases; passing a suite does not establish every code path.
- **Indirect execution:** a reviewed workflow called the module, without a separate whole-module assessment.
- **Not independently reviewed here:** no completeness or correctness claim is made by this reviewer. Another release-review record may cover it.

## Backend modules

All files below are under `app/Modules`.

| Module | Source coverage in this review | Executed evidence or practical boundary |
| --- | --- | --- |
| `Inventory.php` | Focused: list balances, role gates, suppliers, count/use interfaces and movement protection | Inventory suite: 13 cases. New purchasing and expiry cases use real creation/receiving/list services. Existing stock, unknown expiry, receiving dates, counted units, independent count review, immutable receipt history and overreceipts are exercised. |
| `InventoryLots.php` | Direct | New Manila-boundary cases plus inventory suite cover current/expired/unknown stock, FEFO usage, explicit no-expiry, splitting, count correction and quantity preservation. Seven-day cutoff fixed. |
| `InventoryPurchasing.php` | Direct | Purchase request/review/order/partial receipt/cancellation and actor-filter tests. No supplier messages are sent by these services. MySQL concurrent writers were not exercised here. |
| `OperationalReports.php` | Direct | Reports suite: 15 cases, plus new purchasing/catalog/owner-configuration/diner activity tests. Financial aggregation, staff filters, Manila day boundaries, stock reconciliation and sensitive-payload omission are exercised. Missing event prefixes fixed. |
| `TableService.php` | Direct | Table suite: 12 cases; new DOM cases cover busy controls and failed refreshes. Backend guards unpaid orders, food work, stale visits, role-specific kitchen transitions and release replay. |
| `UnliPortions.php` | Direct | Portion suite: 19 cases. Three-piece portions, two distinct first-serving flavors per diner, selected-diner refill limits, expired/held diners and historical replay/continuity are exercised. |
| `PaymentQr.php` | Direct | Table/QR service suite plus new owner activity case exercise permission checks, image type validation, versions, removal tombstone and audit. No scan or actual funds transfer was performed. |
| `Sessions.php` | Focused: individual handoff/completion/expiry, flavor and refill audit interactions | Portion and table suites plus new diner-report case exercise the real service. Not a complete independent review of all session methods. |
| `Catalog.php` | Focused: flavor, menu/category maintenance and actual emitted audit names | New real menu/flavor/category operations establish report inclusion; Unli suites exercise availability rules. Full menu import/editor coverage belongs to the broader review. |
| `Pos.php` | Focused: table/first-serving integration and payment/audit call sites | Real synthetic orders/payments are used in table, report and portion suites. No real tender, production payment or complete checkout review is claimed here. |
| `Reports.php` | Service contract and regression execution; no full independent source review | Maintained reports suite covers opening/closing and immutable snapshots; report generation is exercised throughout. |
| `DiningGroups.php` | Indirect execution | Named-diner handoff, manual completion and expiry exercise synchronization through Sessions. |
| `Finance.php` | Audit/attribution call-site inspection and indirect execution | Maintained report refund tests resolve settlement actors and net receipts. Not a separate adjustment-state/concurrency audit. |
| `MenuOptions.php` | Indirect execution | Flavor availability, duplicate choices and saved order options are exercised through actual table/portion services. |
| `MenuPresentation.php` | Not independently reviewed here | Menu UI/content review is outside this operational assignment. |
| `StockReceiptImages.php` | Indirect execution | Actual QR validation is reached in service fixtures. No independent image-decoder or receipt-photo security audit. |
| `Billing.php` | Indirect execution | Synthetic order/report totals call billing services; tax-rule correctness was not independently researched or certified by this reviewer. |
| `BillingSettings.php` | Audit-event call-site inspection; indirect execution | Receipt-setting events are now owner-scoped in activity reports. Full settings workflow review is outside this assignment. |
| `Penalties.php` | Indirect execution | Existing table/report tests use penalty guards/totals. Not a complete independent assessment of every penalty decision. |
| `CatalogImport.php` | Not independently reviewed here | No import was performed on the live installation. |
| `DefenseSetup.php` | Not independently reviewed here | No classroom/demo setup mutation was performed. |
| `DiscountVerification.php` | Not independently reviewed here | Eligibility and external verification were not reassessed in this operational pass. |
| `InvoiceDocument.php` | Not independently reviewed here | Native PDF rendering and receipt download are covered separately by the shared-app reviewer. |
| `ServiceControl.php` | Retired-module status noted; no active workflow tested independently | No new behavior was added. |

## Operational UI and styles

| Surface | Source and behavior coverage | Confirmed fixes / retained limits |
| --- | --- | --- |
| Inventory JS | Stock, batch review, suppliers, history, purchasing, receiving, usage/waste and counts; role-specific controls; tab/filter/pager behavior; preserved drafts; uncertain writes | Fixed fresh-batch selection, missing timestamp years and read-only empty copy. Backend remains the authority for quantities, dates and permissions. |
| Inventory CSS | Focused inspection of table structure, labels, action wrapping, form/summary layouts, responsive breakpoints, hidden/disabled/focus states | No new CSS defect independently confirmed. Native mobile painting, zoom and screen-reader behavior were not exercised by this reviewer. |
| Reports JS/CSS | Filters, date ranges, staff scope, business-day pagination, empty/error/loading states, displayed labels, CSV escaping/export, scrolling tables and print rules | Fixed Card display label. Source and DOM checks do not certify print pagination or browser download behavior. |
| Table/service JS/CSS | Table search/filter/cards, ready/held kitchen actions, responsive action layout, regular kitchen role controls | Fixed duplicate pending actions and misleading post-commit refresh failures. A replayed closed visit cannot locally advertise a possibly reused table as available. |
| Payment QR JS/CSS | File/type/dimension checks, recipient fields, preview/enlargement, confirmation/removal, reauthentication draft handling, busy and refresh states, uncropped image styles | Fixed the committed-save/failed-refresh path. The supplied QR image is unchanged. Scanner readability and payment receipt require separate real-device/business checks. |
| Shared dialog/date validation | Focused integration observation only | Date range messages use generic more/less wording; this was reported to the shared-app reviewer. This reviewer did not alter shared validation. |

## Current evidence and limits

The operational review contains 131 passing checks across the suites listed in `operations-review.md`. Results carry tested source hashes. Historical results were retained separately from current evidence. A larger project gate or another reviewer's tests may overlap these suites; do not add overlapping counts as though they were distinct user workflows.

No live account changes, outbound email, supplier communication, GitHub operation or real payment was performed in this review. No production database was opened. SQLite tests do not reproduce MySQL locking and concurrency. jsdom exercises DOM behavior and text, not native browser rendering or assistive-technology output. Source inspection alone is not a claim that every possible action/data combination is correct.
