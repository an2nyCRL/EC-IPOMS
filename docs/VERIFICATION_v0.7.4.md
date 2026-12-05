# EC-IPOMS v0.7.4 — verification and limits

## Result and scope

The six active application stylesheets and three embedded document styles were redesigned. The release checks below passed against the final packaged source. The package is a source update, not a deployment to the café.

| Check | Result | Evidence |
| --- | --- | --- |
| Existing frontend regression suites | 8 suites; 150 DOM checks passed. One additional PHP inventory-filter check is reported by the runner separately from the DOM count. | [Frontend results](qa/v0.7.4/frontend-results.json) |
| Buttons, inputs and enumerations | 104 mounted view states across six roles; 2,659 button instances, 361 field instances, 117 option-list instances and 129 executed navigation/filter/report/dialog interactions; zero reported errors, review flags or failures. These counts include repeated controls across views. | [Control inventory](../tests/control-inventory-v072-results.json) |
| Combined stylesheets | 16 source/CSSOM checks passed: declaration values, variables, selectors, retained classes, hidden/error/focus states, selected hover states, responsive control rules, report printing, and QR proportions. | [CSS results](../tests/ui/css-redesign-v074-results.json) |
| Asset cache URLs | Actual PHP shell renders matching SHA-256 URLs for the six stylesheets. The separate asset-version suite also passes 3 checks for changed JS/CSS bytes and independent cache URLs. | [CSS results](../tests/ui/css-redesign-v074-results.json), [asset results](../tests/ui/asset-versions-results.json) |
| Syntax and source structure | 9 checks passed, including PHP syntax for 161 files and syntax of all public JavaScript modules. | [Source results](qa/v0.7.4/source-results.json) |
| Presentation-only comparison | 192 runtime files compared with the pinned complete v0.7.3 ZIP: 179 byte-identical, exactly 13 permitted changes, no new or missing runtime files. | [Delta report](qa/v0.7.4/presentation-delta.json) |
| Receipt HTML | 13 actual HTML/snapshot/privacy checks passed. | [Receipt results](qa/v0.7.4/receipt-html-results.json) |
| Offline layout inspection | 12 actual-module DOM snapshots, each rendered at 1440px and 390px with an offline document renderer: 24 renderings. No external resources were fetched. | [Snapshot index](qa/v0.7.4/design-snapshots/index.html), [render manifest](qa/v0.7.4/static-visuals/manifest.json), [inspection notes](qa/v0.7.4/static-visuals/inspection-notes.json) |

The historical v0.7.3 backend, owner HTTP, Docker-orchestration and mail-related test evidence remains under its original version. Those suites were not all rerun for this presentation release and are not counted as fresh v0.7.4 checks.

## What the source comparison establishes

The complete v0.7.3 archive is pinned to SHA-256:

```text
02c4fa004ae68d85849a0373fd60b59b4255e7812be482f5ab4737b6f73be7f4
```

The verifier checks the archive's CRC and runtime manifest, then compares every runtime file. It permits only:

- The six loaded stylesheets.
- CSS inside the two `InvoiceDocument.php` style blocks. Source outside those blocks is identical, and the PDF templates retain their geometry, font metrics and page-break rules.
- The exported HTML receipt CSS and version queries in `app.js`; the `service-v064.js` import version query.
- `VERSION`, the shell's fallback asset version and theme color, manifest colors, and SVG icon colors.

The database schema and migrations, account/owner permissions, password checks, email links, transaction and stock calculations, Unli rules, configuration and deployment scripts are byte-identical to v0.7.3. The GCash image is byte-identical too. This is a source preservation claim; it does not inspect the user's live database.

## Issues found and corrected during this redesign

- Selected navigation and account tabs could lose their colored marker/underline on hover because a hover selector had higher priority. Selected states now retain their visual cue.
- Auth fields could fall back to 15px between 601px and 900px and on a wider coarse-pointer tablet. The 16px input rule now covers those profiles.
- The shared reveal-password control was 42px high inside its input. Its target is now 44px, with a corresponding 46px field.
- Menu descriptions now declare wrapping explicitly and stay within their cards. The current-order heading can use the remaining header space.
- The mobile inventory search inherited `flex: 1` with a zero basis, which could override the intended full-row width. It now has a full-row flex basis on phone layouts.
- Repeated, contradictory historical theme overrides were replaced by organized component styles and shared variables.

## Limits of the DOM and control checks

The tests execute the real JavaScript modules using jsdom, synthetic PHP-generated data, and mocked responses. They can verify event wiring, validation, hidden/disabled states, preserved drafts, supported selections, stale/error states, generated markup and particular interactions. They do not measure browser geometry.

The control inventory opens pages, filters and dialogs. It does not submit real payments, inventory mutations or owner changes. Its base fixture lacks some decision-ready approval/correction states and active-diner branches; those limits are in its result file. Additional synthetic active-diner and owner-invitation states are included in the design snapshots. None of this sends email or touches the café's records.

The stylesheet checker parses original declarations, resolves variables, validates values/selectors, and checks the combined cascade with explicit phone, tablet, desktop and coarse-pointer media conditions. Hover is simulated with a selector of equivalent specificity. It verifies intended styles, not actual touch hardware or rendered dimensions.

## Limits of the offline previews

The preview files use the actual application DOM and current CSS, with explicitly synthetic data. The HTML files contain no application scripts; opening one shows a captured state, not a working POS.

The PDFs/PNGs are made with WeasyPrint 70.0, a document renderer. The helper selects responsive width rules, hides closed disclosures/dialogs and nonvisual inputs, isolates open dialogs and substitutes document-friendly viewport behavior. Every substitution and warning is recorded in the render manifest.

Login hierarchy, matching errors, menu text wrapping, stock records, report text and the overall palette were inspected. Native browser focus, scrolling, sticky containers, SVG strokes, placeholders, form-control intrinsic sizing, line clamping and dialog top-layer placement remain outside this method. In particular, the document renderer collapses some flavor-row flex sizing; its flavor images are **not evidence that browser flavor-row spacing or touch geometry passed**. Use the static HTML in an actual browser or the updated application to inspect those details.

A fresh Dompdf render was not completed in this environment because its production dependency was not installed. An attempted broader customer-summary suite passed its 16 HTML/source cases but could not pass the mandatory PDF case for that reason. The separate 13-check receipt HTML suite passed, and the presentation delta verifies unchanged PDF geometry. Do not describe this release as physically printed or PDF-renderer verified.

## Checks on the installation

After following [the update guide](../UPDATING_v0.7.4.md), check the same saved address in the desktop browser and intended tablet:

1. Reload the interface and confirm the neutral palette, light navigation and red current-page marker.
2. Tab through login, reveal/hide the password, and submit empty fields to inspect the matching errors.
3. Search the menu, add an item, open the phone cart, and close/reopen dialogs. Confirm text and actions remain visible at the intended display size.
4. Select two first-serving flavors for a one-person test order and verify three pieces per selection. Inspect selected and disabled states; use a permitted test/demo environment for payment or kitchen mutations.
5. Review inventory search and controls, long tables, generated reports and print preview. Inspect Staff access, Owners and My account with the appropriate roles.
6. Scan the original QR on the actual device and confirm the recipient in the payment app before customer use.

Native browser/device rendering, Docker operation, MySQL upgrades, SMTP inbox delivery, external Tailscale access, payment-provider confirmation and physical printing were not executed here.

## Reproduce the source checks

The frontend harness requires PHP with PDO SQLite, Node.js and a `node_modules` directory containing jsdom. The CSS harness also requires Python with tinycss2. The offline renderer additionally uses WeasyPrint, cssselect2, lxml and PyMuPDF.

```sh
python3 docs/qa/v0.7.4/run-frontend.py --php /path/to/php --dom-modules /path/to/node_modules
```

For the combined stylesheet check, set `ECIPOMS_PHP`, `ECIPOMS_DOM_MODULES`, `ECIPOMS_CSS_PYTHONPATH`, and `ECIPOMS_CSS_BASELINE` to your tooling and the separately extracted v0.7.3 `public/assets` directory, then run:

```sh
node tests/ui/css-redesign-v074.cjs
```

For the exact runtime comparison, retain the original complete v0.7.3 archive:

```sh
python3 tools/check_presentation_delta_v074.py --baseline /path/to/EC-IPOMS_v0.7.3_Complete.zip
```

Source, content and ZIP checksums are included in `source-manifest.json` and `MANIFEST.sha256`. The aggregate current evidence is [verification.json](qa/v0.7.4/verification.json). These identify what was checked; they are not a deployment or browser acceptance record.
