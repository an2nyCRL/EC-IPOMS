# UI/UX review — v0.7.1

The review covered the current application source and the actual JavaScript modules in a DOM runtime. Each main owner screen was mounted from fresh PHP-generated synthetic responses and checked for a single main heading, labeled form controls, duplicate element IDs and runtime errors. Role-specific and failure-state interactions were checked separately. This is not a rendered-browser pass or a claim that every pixel has been inspected.

## Screen coverage

| Area | Review and interaction coverage |
| --- | --- |
| Sign in | Individually blank and simultaneously blank fields, focus, password visibility, loading and duplicate submissions |
| Employee and first-owner registration | Role choices and descriptions, draft retention, owner restriction messaging, resend and navigation races |
| Email-link completion and password recovery | URL-token removal, matching passwords, expiry/resend messages, completion and stale-response behavior |
| Overview | All six role workspaces and appropriate operational shortcuts |
| Point of sale | Menu controls, labeled search/filters, cart/table context, sample descriptions/sizes and first flavors |
| Order history and details | Page mounting, saved first-serving payload, payment entry and actor information |
| Payment collection | Cash/noncash field switching, merchant reference/confirmation, supplied QR, larger QR view and preserved draft |
| Tables and dining | Existing-visit Add order, release confirmation, status/action wrapping and navigation errors |
| Unli diner service | Existing timer/handoff/refill workflows and role-specific financial-action restrictions |
| Kitchen queue | Regular ticket refresh alongside initial batches/refills; no kitchen financial values |
| Inventory | Tabs, search, unit/cost validation, expiry policies, receiving, usage, counts and saved-versus-refresh-failed handling |
| Purchase requests and deliveries | Estimated totals, duplicate lines, partial quantities, hidden zero-line batch fields, over-receipt feedback and keyboard focus |
| Suppliers and batch review | Current forms, required batch labels, role actions, archive/history continuity and responsive styles |
| Menu management | Menu items, flavor availability, portion setup and dining-table sections reviewed in source; main screen control audit |
| Leftover charges and approvals | Existing main screens, role-specific actions, shared dialog validation/focus and recorded reasons |
| Payment corrections | Existing correction/history screen; no new refund workflow introduced |
| Reports and closing | Stock-only access, independent day-load failure, locked filters, previous-result labeling, all-section/all-row CSV and print contract |
| Staff access | Pending-first view, search/status filtering, role descriptions, preserved drafts, conflicts, reauthentication and named deactivation |
| My Account | Phone/emergency details, security disclosures, field errors, password-change sign-out and preserved completion message |
| Payment QR settings | Bundled image and saved override, name, upload/type validation, larger preview, draft preservation and persistent removal |
| Receipt settings | Current customer-summary screen and labeled fields; existing historical receipt preservation behavior retained |
| Public receipt access | Customer entry instructions and malformed-link handling without staff controls |
| Shared navigation and dialogs | Current-page indication, skip link, heading focus, request locks, field errors and help-text associations |

## Layout changes reviewed in source

- Main navigation scrolls independently, with its sign-out controls retained.
- Mobile and tablet inputs use readable text sizes. Buttons used for password visibility and major service actions retain touch-sized controls.
- Contact forms collapse to one column. Staff and inventory status controls wrap or scroll rather than expanding the page.
- Inventory/day tables have labeled card styles on narrow screens; report tables retain controlled horizontal scrolling with accessible names.
- Long item, recipient and staff names wrap. Table and kitchen action groups can wrap.
- Dialog headings and actions remain reachable; field/error focus has scroll margins. The enlarged QR retains the supplied image's aspect ratio and can scroll on a short viewport.
- Reduced-motion preferences disable decorative transitions. Decorative menu space was reduced.

CSS review and DOM checks cannot establish actual text wrapping, keyboard occlusion, touch ergonomics, camera scanning, print pagination or pixel contrast on a physical screen. A rendered browser review was attempted, but the CLI Chromium binary was unavailable and the supported cloud browser could not connect to the local preview. Further error-page inspection was policy-blocked, so that route was stopped.

## After-update device review

Run this on the Mac and the devices intended for the counter and kitchen, using the existing application address:

1. Hard-reload the Mac page; reopen the address on each tablet/phone. Confirm that the expected updated controls are present.
2. On sign-in, leave both fields blank, then each field separately. Confirm that the matching inline errors are readable and the eye button changes the password visibility.
3. Sign in as the relevant role. Open every permitted navigation entry and check that the main action remains reachable in portrait and landscape.
4. At the cashier workspace, check menu cards, search, the cart and its mobile View order button. Check first-flavor quantities and an existing table's Add order flow in the demonstration data.
5. Open GCash checkout and Enlarge QR. Scan without submitting payment and verify the recipient in the payment app. Confirm the displayed amount is clear. Actual collection still requires receiving-account verification.
6. At the kitchen workspace, check queue readability, pending/preparing/ready states, named handoffs and refill controls at the expected working distance.
7. In inventory, inspect expiry warnings, a partial delivery form, supplier information and a physical-count form. On narrow screens, check that every value remains associated with its label.
8. Generate each permitted report. Check filters, the date range, staff attribution, current-stock labels, CSV contents and Print / save PDF on the actual browser.
9. Verify a real registration/recovery email arrives and that its link opens the saved current address. These checks require the configured SMTP worker.
10. Inspect the unchanged existing accounts, past orders/receipts and stock balances, and verify the remote address from a different internet connection.

Use the café's existing demonstration/test records for workflow demonstrations. The source review did not create live orders, contact staff, send email or perform a payment.
