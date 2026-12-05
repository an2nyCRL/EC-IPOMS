# EC-IPOMS v0.7.7 — Verification and limits

This report describes checks on the packaged v0.7.7 source. Current UI checks are separate from the historical v0.7.6 backend and deployment evidence. No live café data or external account was used.

## Executed checks

| Area | Result | Evidence and scope |
| --- | --- | --- |
| Maintained interface scenarios | **150 DOM checks passed** | [Results](qa/v0.7.7/frontend-results.json). Actual JavaScript modules, disposable PHP-generated fixtures, jsdom and synthetic HTTP. Covers accounts, orders, table/kitchen/flavor workflows, inventory and reports. |
| Email-only account flows | **14 checks passed** | [Results](qa/v0.7.7/email-only-results.json), [runner](../tests/ui/email-only-v077.cjs). Signup, recovery, owner invitations, confirmation/reveal controls and optional contacts remain usable even when stale fixtures advertise SMS. |
| Stylesheets | **15 contracts passed** | [Results](qa/v0.7.7/css-contract-results.json). All six active stylesheets parse; custom properties, declarations, selectors and selected cascade states validate. This is not a browser layout engine. |
| Loaded asset versions | **3 checks passed** | [Results](qa/v0.7.7/asset-versions-results.json). Actual PHP shell renders matching content-hash URLs. Updated module imports also use v0.7.7. |
| Source syntax/structure | **9 checks passed**, including 171 PHP files | [Results](qa/v0.7.7/source-results.json). PHP/JavaScript syntax, autoload paths, retired-control placeholders and public-source boundaries. |
| Control inventory | **104 states, no recorded errors or failures** | [Results](qa/v0.7.7/control-inventory-results.json). 2,659 button instances, 361 field instances and 117 select-enumeration instances inspected; 129 navigation/filter/dialog/report interactions executed. Repeated instances are not distinct features. |
| Runtime preservation | **201 files compared; 14 changed, 187 identical** | [Results](qa/v0.7.7/runtime-delta.json). The six CSS/JS pairs, release version and shell fallback account for the changes. Backend/API/configuration/deployment and all 30 database files remain identical. |
| Protected artifacts | **Exact byte matches** | The supplied receiving QR and the previously corrected SDD match their pinned SHA-256 values. The SDD's format and clickable Table of Contents were not edited. |
| Static design evidence | **37 states captured; 111 previews rendered** | [Review guide](qa/v0.7.7/README.md), [gallery](qa/v0.7.7/index.html), [snapshot manifest](qa/v0.7.7/snapshots/manifest.json), [render manifest](qa/v0.7.7/static-visuals/manifest.json). Widths: 1440, 900 and 390px. All fixture identities and payment placeholders are synthetic. |
| Native browser layout | **Not run** | [Status](qa/v0.7.7/browser-layout/manifest.json). Chromium is unavailable in this environment; its normal installation attempt was blocked. No native-browser pass is inferred from document rendering. |

The maintained runner reports 151 checks because one PHP inventory-filter case is repeated alongside the UI scenarios. The 150 DOM count excludes it. The control inventory and other suites overlap in behavior, so no grand total is asserted across every row.

### Historical restoration gate

The v0.7.6 email-only suite included a one-time requirement that account JS/CSS exactly match v0.7.4, because that release restored those assets when retiring SMS. That byte-equality condition cannot apply to a deliberate v0.7.7 redesign. Its observed mismatch is retained in [historical-restoration-gate-results.json](qa/v0.7.7/historical-restoration-gate-results.json).

The [v0.7.7 email-only runner](../tests/ui/email-only-v077.cjs) preserves the fourteen behavioral cases and omits only that version-specific restoration check. All fourteen pass. The historical runner and its original release result remain available.

## Visual inspection

The captured states include sign-in and errors, employee and first-owner registration, recovery, pending/active/inactive/rejected employees, search with no results, expanded private contacts, owners and invitation/change forms, My Account, populated orders, tables, refills and flavors, kitchen, stock/batches/purchasing, purchase detail and receiving dialogs, stock-count review, reports, QR settings, and change approvals.

The staff approval previews show the original uncontained layout replaced by a bordered identity record, a labeled role summary, a separate decision area and a contact disclosure. Long synthetic names/emails and expanded emergency contacts are included.

WeasyPrint is a document renderer. Its native-control sizing, flex/grid interpretation, horizontal overflow, SVG symbols, dialog positioning and flavor-button rendering can differ from a browser. The review guide records these limits, including flavor rows that overlap in the approximation and oversized native-style buttons. These differences were checked against the source; no unsupported claim of a real-browser defect or pass is made. The previews are inspection aids, not pixel-perfect screenshots of Safari or Chrome.

## What was not executed

- No native Safari/Chrome/Edge session, physical tablet/phone, browser autofill, touch navigation, live modal focus/scroll or assistive-technology acceptance.
- No actual SMTP inbox delivery, owner/employee creation on the café, real GCash collection or physical printing.
- No Docker-engine update, native macOS/Windows commands, real MySQL service, concurrent database transaction test or backup restore.
- No GitHub upload, public deployment or change to the running café installation.

The unchanged backend/deployment implementation retains its [v0.7.6 evidence](qa/v0.7.6/verification.json); those service suites were not rerun or relabeled as new v0.7.7 proof. A byte-preservation check establishes what remained unchanged, not that production services were exercised.

## Reproduce the current checks

Use PHP 8.4 with the project's extensions and PDO SQLite, Node.js with jsdom, and Python with tinycss2. Rendering also needs WeasyPrint and PyMuPDF. Use locally installed dependency locations; no café credentials are needed for these synthetic checks.

```sh
export ECIPOMS_PHP=/absolute/path/to/php
export ECIPOMS_DOM_MODULES=/absolute/path/to/node_modules
python3 docs/qa/v0.7.7/run-frontend.py --php "$ECIPOMS_PHP" --dom-modules "$ECIPOMS_DOM_MODULES"
node --experimental-vm-modules tests/ui/email-only-v077.cjs
node tests/ui/css-redesign-v074.cjs
node tests/ui/asset-versions.cjs
PHP_BINARY="$ECIPOMS_PHP" ECIPOMS_SOURCE_CHECK_OUTPUT=docs/qa/v0.7.7/source-results.json python3 tools/check_source.py
node --experimental-vm-modules tests/ui/control-inventory-v072.cjs
python3 tools/check_presentation_delta_v077.py --verify-recorded
```

`ECIPOMS_CSS_PYTHONPATH` can identify an external tinycss2 installation. The source checker accepts `NODE_BINARY` when needed. The older filenames above identify maintained tests, not the version of the application source being executed.

To capture and render the current UI:

```sh
node --experimental-vm-modules tests/ui/design-snapshots-v077.cjs docs/qa/v0.7.7/snapshots
python3 tests/ui/render-design-v074.py docs/qa/v0.7.7/snapshots docs/qa/v0.7.7/static-visuals --widths 1440,900,390
```

The [native Chromium harness](../tests/ui/browser-design-v077.cjs) can be run in a development environment with Playwright and Chromium installed. It inspects the captured static DOM's CSS and disclosure layout; it does not test live authentication, payment or application event handlers. Use the running local app for those acceptance checks.

## Confirm after applying the update

Open the saved application address and reload the page. In **Staff access**, review an applicant, open private contacts, change the selected role, cancel a rejection confirmation, and switch between status views. In **Owners**, inspect the invitation and account-change forms. Complete actual account decisions only when they are intended.

On the intended laptop/tablet/phone, confirm readable wrapping, access to every tab/action, visible keyboard focus, password reveal controls, and usable dialogs. Use a separate evaluation installation for test sales, payments, receiving, waste or account changes. The [update guide](../UPDATING_v0.7.7.md) explains the protected overlay and updater steps.
