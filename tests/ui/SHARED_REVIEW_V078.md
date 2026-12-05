# Shared workspace review — 0.7.8

Reviewed on 5 December 2026. All operations in this review used disposable PHP fixtures and synthetic HTTP responses. No live account, order, payment, inventory or staff record was changed.

## Corrected behavior

1. **Uncertain order saves retain their original submission key.** Table selection, kitchen notes and the first-serving editor are disabled while saving or checking an uncertain result. The flavor action also checks cart mutability before opening, after its read and before accepting changes. Retrying checks the prior saved result and uses the same submission key.
2. **Saved payments stay visibly saved when a later read fails.** The payment result appears before loading the customer copy. A failed copy read leaves a customer-copy retry for the recorded payment, without another collection action. A failed diner-registration read leaves a registration action. Access revocation still clears the workspace; stale reads cannot overwrite a newer view.
3. **Saved orders remain recoverable after a failed detail read.** Clearing a successfully saved cart now leaves the saved order number and an action to reopen it. It does not repeat order creation.
4. **The phone cart resets correctly on a wider layout.** The menu becomes interactive again, the cart returns to region semantics and background controls lose their temporary inert state. Quantity changes preserve keyboard focus; removing the last line returns focus to the visible cart close control.
5. **Navigation state matches the visible drawer.** Resizing closes the drawer and resets its expansion announcement.
6. **Café dates are consistent.** The workspace header uses Asia/Manila, matching transaction and business-date displays. Historical timestamps include their year in order history, order details and customer payment summaries. Shared date-range errors say “earlier” or “later.”
7. **Table scope is explicit.** Table-specific Unli views display their scope and a Show all diners action. The kitchen's Active Unli diners shortcut resets a previous table filter.
8. **Cart quantities match the server boundary.** Menu/flavor lines stop at 1,000. Increment controls and unflavored item cards disable at the boundary, and the cart explains the limit. Action guards also reject a further increment.
9. **Form and copy details are consistent.** Order search uses a submit button and custom inline validation. Paid order details and history say Order total. The Leftover charges heading matches its navigation label. Mark ready asks the operator to confirm prepared food awaiting handoff. Retained legacy new-password fields use the same 6–15 character policy, counting normalized Unicode code points without HTML truncation.
10. **Navigation has intentional icons.** Tables, receipt settings and payment QR use table, receipt and QR symbols. Shared module imports use the 0.7.8 asset version.

## Verification

| Suite | Passed | Failed |
| --- | ---: | ---: |
| Maintained frontend contracts | 19 | 0 |
| Maintained workspace UX 0.7.1 | 26 | 0 |
| Maintained workspace UX 0.7.2 | 27 | 0 |
| Responsive and navigation regressions | 9 | 0 |
| Transaction recovery and boundary regressions | 7 | 0 |
| Combined stylesheet and CSSOM contracts | 15 | 0 |
| **Total** | **103** | **0** |

The seven initially reproduced shared-flow regressions failed before their fixes. The new suites also cover later copy failure, a delayed copy after navigation, access loss after payment, diner-registration failure, quantity boundaries and saved-order read failure.

Current evidence is retained in:

- `shared-maintained-v078-results.json`
- `responsive-review-v078-results.json`
- `transaction-review-v078-results.json`
- `shared-css-v078-results.json`

These reports include individual checks and source hashes. Historical result JSON files were restored after running their maintained suites. JavaScript syntax validation also passed.

## Practical limits

DOM tests use the actual staged ES modules with fresh PHP/PDO fixture responses. Fault injection represents interrupted requests and failed subsequent reads; it does not represent a real payment-provider settlement. CSS verification checks parsing, cascade and computed styles under explicit media profiles. It does not measure native browser geometry, tablet touch behavior, camera QR scanning or physical print output.

The installed Chromium launcher has no browser executable behind it, so this agent did not perform a local native-browser run or retry the previously blocked download. The separate live-site browser review does not establish that the staged 0.7.8 changes are already deployed.
