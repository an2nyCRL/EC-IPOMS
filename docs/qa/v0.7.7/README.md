# v0.7.7 design review evidence

Review date: **5 December 2026, Asia/Manila**.

This folder records the UI review of the v0.7.7 source. The employee approval screen was a priority: earlier fixtures had no pending registrations, so this review adds a pending employee with a long name, a long email address, a requested Kitchen Staff role and emergency-contact details.

## What was checked

| Evidence | Result | What the result establishes |
| --- | --- | --- |
| Actual application DOM control audit | 104 captured states; 2,659 button instances; 361 field instances; 117 option-list instances | Controls, labels, referenced IDs, navigation destinations and action bindings were inspected across six employee/owner roles and public account screens. Counts include repeated controls across states, not unique features. |
| Executed DOM interactions | 129 navigation, tab, filter, dialog and report interactions; zero reported errors, unresolved controls or failed steps | The actual JavaScript modules mounted and the selected interactions ran against disposable PHP fixtures and mocked HTTP. Mutating confirmations were not submitted. |
| Extended design captures | 37 states with all six application stylesheets | Includes the previously omitted approval record, private contacts, owner invitation and access editor, account settings, inventory details and payment-preview states. |
| Offline visual renders | 111 document renders: 37 states at 1440, 900 and 390 pixels | Provides reviewable CSS/DOM document approximations with exact source hashes. This is not native browser geometry evidence. |
| Native Chromium audit | **NOT RUN** | The available Chromium wrapper had no browser executable. Playwright launch failed; the normal browser installer was blocked by an HTTP 403. No alternate route or permission bypass was used. |

The control audit is recorded in [tests/control-inventory-v072-results.json](../../../tests/control-inventory-v072-results.json). The design source hashes and state list are in [snapshots/manifest.json](snapshots/manifest.json). The renderer and every warning are recorded in [static-visuals/manifest.json](static-visuals/manifest.json). Native-browser status is recorded separately in [browser-layout/manifest.json](browser-layout/manifest.json).

## Open the review

Open [index.html](index.html) for the complete gallery. Each state links to its inert HTML, image and PDF at all three widths. The HTML includes the actual captured DOM and CSS, but its application scripts are removed; it is a visual inspection file, not a working POS demo.

The contact sheets provide an overview of all 37 states:

- [1440-pixel contact sheet](contact-sheet-1440.png)
- [900-pixel contact sheet](contact-sheet-900.png)
- [390-pixel contact sheet](contact-sheet-390.png)

Contact sheets show only the top inspection viewport. Individual PNGs show the first document page; PDFs retain all pages. The all-employees screen and some active-employees views extend beyond the first page, so use their PDFs to inspect the remaining records.

## Review findings

The approval record now has a visible card boundary, a labeled identity section, a requested-role summary, a separate approval area and a private-contact disclosure. The long synthetic email wraps inside the record. At the 390-pixel inspection width, identity and private-contact values stack vertically and the primary approval action spans the available card width. The [immutable v0.7.6 baseline at 390 pixels](baseline-staff/18-staff-private-contacts-390.png) showed these same details as a largely uncontained vertical sequence; the new record has a clear reading order and visual grouping.

The owner-management capture includes two synthetic owners, a pending invitation, an expired invitation and an open change-to-employee editor. The editor groups the consequence of the change, replacement role, reason, acknowledgement and actions. The My Account capture groups personal information and emergency contacts separately from the collapsible security forms.

Inventory captures include stock levels, batches and expiry, purchasing, purchase-order details, delivery receiving, a new purchase request and a physical-count detail. The detail screens group the record identity, summary values, notes, line items and history. Long synthetic supplier and employee names are included. The order captures cover pending payment, a synthetic paid state and a cancelled state, with separate attribution and action areas. The proposal capture contains nested values to exercise the readable review layout.

The payment-preview captures use an illustration explicitly labeled **“SYNTHETIC / NOT A PAYMENT QR.”** They do not embed the café's supplied payment QR or a real receiving account. Empty, configured and enlarged-preview states are included. No payment was submitted or scanning result claimed.

The maintained control audit found no duplicate IDs, unnamed buttons or fields, missing active ARIA references, unknown application actions, unresolved inspected bindings, or duplicate/empty option values in its 104 captured states. This does not establish that every possible production data combination or confirmation path was executed.

## Important visual limits

WeasyPrint is a paged document renderer. It is useful for inspecting text hierarchy, grouping and broad responsive rules, but it is not Chrome, Safari, Firefox or a tablet emulator. Its warnings include unsupported scrolling, sticky positioning, file-input pseudo-elements, SVG stroke styling and some CSS sizing features.

In these previews, native button widths and dialog-header sizing can differ from browsers. Horizontal tabs and tables cannot be scrolled in a PDF. Sticky navigation, dialog headers and mobile cart controls are placed in ordinary document flow; open dialogs are isolated for inspection. Native modal backdrops, focus trapping, keyboard restoration, touch interaction and screen-reader behavior are not reproduced.

The flavor-choice preview exhibits overlapping rows in the document renderer. Source review found no fixed row height, absolute positioning, negative margin or later rule that collapses the production flavor cards: the button has a 64-pixel minimum height and the mobile grid uses one column. This remains an **unverified rendering difference**, not a confirmed browser defect or a browser pass. A real-browser check is still needed for flavor-card height, dialog headers, responsive navigation and scrollable tabs/tables.

No live account, email inbox, SMTP server, production database, stock balance, owner-access change or payment was used by this design harness. Synthetic operational and account states exercise presentation; they do not replace backend authorization or live-service testing.

## Reproduce the checks

Use the project's supported PHP runtime and a Node environment with `jsdom` available. If dependencies are installed outside the project, set `ECIPOMS_PHP` to the PHP executable and `ECIPOMS_DOM_MODULES` to that environment's `node_modules` directory. Run from the project root:

```sh
node --experimental-vm-modules tests/ui/control-inventory-v072.cjs
node --experimental-vm-modules tests/ui/design-snapshots-v077.cjs docs/qa/v0.7.7/snapshots
```

The capture script supports `ECIPOMS_QA_VIEWS` as a comma-separated list of snapshot names and `ECIPOMS_QA_SOURCE` as an optional alternate source root. This allowed a read-only comparison against the v0.7.6 handoff without editing it.

With WeasyPrint, PyMuPDF, lxml, tinycss2 and Pillow installed in the selected Python environment:

```sh
python tests/ui/render-design-v074.py docs/qa/v0.7.7/snapshots docs/qa/v0.7.7/static-visuals --widths 1440,900,390
python tests/ui/design-review-index-v077.py docs/qa/v0.7.7
```

For actual Chromium layout evidence, install Playwright and its Chromium browser through the normal supported installer on a machine where the download is available. Then run:

```sh
node tests/ui/browser-design-v077.cjs docs/qa/v0.7.7/snapshots docs/qa/v0.7.7/browser-layout
```

The browser harness accepts `ECIPOMS_BROWSER_MODULES` for an external `node_modules` directory and `ECIPOMS_BROWSER_EXECUTABLE` for an already installed Chromium executable. It checks full-page width, clipped visible controls, names for visible controls, duplicate IDs, small target warnings and the native private-contact disclosure. It blocks nonlocal network requests and uses only the captured synthetic files. A successful run would establish native layout results for those snapshots; live application workflows still need their own test.

For the live laptop review, check staff filtering and contact disclosures at desktop, tablet and phone widths; open and close the owner invitation/access editor; use keyboard navigation in real dialogs; verify the flavor chooser still selects a three-piece portion with one tap; scroll long tables and status tabs; and confirm the browser's file picker and enlarged payment QR display correctly. Use synthetic/demo records for confirmation actions.
