# EC-IPOMS v0.7.4 — interface redesign

This release replaces the six active stylesheets with one consistent visual system. It builds on the complete v0.7.3 project and preserves the existing café data model, account permissions and operating rules.

## What changed

| Area | Presentation changes |
| --- | --- |
| Navigation | Light sidebar, compact café wordmark, clear red marker for the current page, simpler top bar, consistent menu icons and readable section labels. The mobile drawer remains scrollable with an explicit Close control. |
| Shared interface | Warm neutral canvas, white surfaces, dark text and restrained brick-red actions. Small corners, thin rules, no gradients, no blurred backgrounds, and no floating-card shadows. Dialogs and transient notifications retain a modest shadow. |
| Forms and dialogs | Consistent field borders, labels, inline messages and spacing; visible keyboard focus; explicit disabled/busy states; mobile/tablet input text at 16px; reachable dialog actions. Auth field errors reserve equal space beneath both fields. |
| Sign-in and account setup | Compact headings and form widths, understated café identity, straightforward sign-in/recovery/registration links, and a clear reveal-password control. No oversized promotional hero. |
| Register | Plain menu cards keep category, item name, description, serving size and price together. Decorative color strips are removed. The current order has a clear top rule, aligned amounts and consistent quantity controls. Phone layouts retain the fixed View order action and expandable cart. |
| Tables and kitchen | Flat table cards and kitchen tickets, distinct occupied states, clear order rows, readable preparation details, and consistent action placement. |
| Wing flavors | Rectangular selection rows with square check marks, a visible selected border, readable three-piece counts and separate group/diner inputs. Error and complete states remain distinct. |
| Inventory and purchasing | Joined stock totals, underline tabs, ruled records, restrained status labels, simpler receiving/purchasing forms, and responsive row labels. |
| Reports | Plain business-document headers, aligned amounts, ruled summary totals, readable filter controls and metadata. Existing horizontal scrolling and complete print/export workflows remain. |
| Staff and owners | Employee and owner records use clear row divisions; invitation forms and access editors appear within their related section. Account security settings remain expandable. |
| QR payment | Neutral payment/settings panels, a clear enlarged-QR dialog, and an unclipped white background around the original image. |
| Receipts | Screen receipts, downloaded HTML copies and embedded PDF-template styles use the same neutral palette. PDF layout dimensions and receipt values are preserved. |

Small desktop row actions can be 40px high; primary, quantity and reveal controls are at least 44px. Coarse-pointer and tablet/phone rules raise compact row actions to 44px. Text, borders and selection indicators use shared variables in `public/assets/app.css`.

## Business behavior retained

- First-owner setup and multiple owners work as documented in [Owner accounts](OWNER_ACCOUNTS_v0.7.3.md). The isolated [owner-registration demo](OWNER_DEMO_v0.7.3.md) remains available for the teacher.
- Employee self-registration, owner approval, five-minute email links, password checks and individual action attribution are unchanged.
- A first Unli serving remains **two distinct flavors per diner, three pieces each**. Selecting a flavor selects its full portion. Group shortcuts and refill limits are retained.
- Table visits, add-on orders, kitchen preparation, inventory batches, purchasing, stock counts, financial totals, reports and role restrictions are unchanged.
- The supplied GCash QR is byte-identical to the previous release. Saved replacements and saved removal still take priority over the bundled image.
- No database migration was added after v0.7.3. The latest migration remains `013_owner_access`.

The intentionally empty `control.css` compatibility file remains empty. The retired POS Controls screen is not loaded or restored.

## Install the redesign

Follow [UPDATING_v0.7.4.md](../UPDATING_v0.7.4.md). Extract the release separately, back up the existing source, use the guarded `ditto` merge, run the updater preflight, and then apply the update. Keep the existing `~/Documents/EC-IPOMS-v0.6.3` folder and `ec-ipoms-fresh-063` Docker identity.

After a successful update, open the same saved address and reload with **Command–Shift–R**. Stylesheet URLs are derived from their contents, so changed CSS receives fresh URLs. Application import versions and the browser/app color theme are updated too.

## Verification scope

See [VERIFICATION_v0.7.4.md](VERIFICATION_v0.7.4.md) for fresh results and reproducible commands. Automated checks cover actual application modules with synthetic data, source preservation, stylesheet contracts, asset URLs and receipt HTML. Offline document previews provide additional layout inspection; they do not reproduce native browser behavior.

Desktop Safari/Chrome, iPad/Android rendering, real scrolling and focus, native dialogs, physical QR scanning, Docker deployment and live email delivery must be checked on the actual installation. This package has not been deployed to the café from this environment.
