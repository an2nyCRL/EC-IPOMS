# Frontend contract checks

`frontend-contracts-v070.cjs` imports the actual `app.js` and its auth, inventory, reports, table service, and payment settings modules into jsdom. It generates its response fixtures afresh by running `frontend-contract-fixture-v070.php` against a disposable PHP/PDO SQLite database. HTTP is mocked; there are no real staff accounts, emails or payments in these tests. The supplied QR can be read locally as fixture data; it is never submitted to a payment provider.

Install jsdom into a separate test dependency directory. Set `ECIPOMS_DOM_MODULES` to that directory's `node_modules` path, or make `jsdom` resolvable by Node normally. Set `ECIPOMS_PHP` if PHP is not on your PATH. PHP must have the extensions used by the existing fixture suite, including PDO SQLite.

Run from the project directory:

```sh
ECIPOMS_DOM_MODULES=/path/to/test-dependencies/node_modules ECIPOMS_PHP=/path/to/php node --experimental-vm-modules tests/ui/frontend-contracts-v070.cjs
```

The suite checks individual and simultaneous blank login fields, password visibility and eye icons, self-registration choices, password reset completion, all six role workspaces, account fields, table add-ons, saved first-serving flavor payloads, GCash merchant-proof validation, password reauthentication without automatic save replay, inventory batch expiry receiving fields, repeated report mounts, and regular kitchen queue polling.

Results are written only after execution to `tests/frontend-contracts-v070-results.json`, including a timestamp and hashes of the tested frontend sources. The test-only export appended while loading `app.js` never changes the production file.

These checks do not establish visual layout, device compatibility, real browser image decoding, authenticated HTTP boundary behavior, mail delivery, MySQL concurrency, or live merchant payment verification. Use the native PHP suites for domain and authorization tests. `reports-and-qr-v070.cjs` is a separate Playwright browser runner for an environment where Chromium is permitted to launch; it is not recorded as a rendered-browser pass for v0.7.1. See the current verification guide for the concrete browser-access limitations.


## v0.7.1 interaction suites

- `auth-ux-v071.cjs`: account form errors, focus, drafts, request races, pending staff and reauthentication.
- `inventory-reports-v071.cjs`: units/expiry, partial receiving, safe retry, refresh failures, report filters, independent failures, complete export contents and keyboard focus.
- `workspace-ux-v071.cjs`: main-screen controls and headings, navigation focus, supplied QR enlargement, preserved payment draft, flavor controls, shared dialog errors, password-change completion and public receipt entry/failure states.

The baseline file exports `openApp`, `fixture` and `settle` for those test modules and runs its own checks only when executed directly. These exports are test infrastructure; production modules do not expose them. Run every DOM suite with `--experimental-vm-modules` and the same `ECIPOMS_DOM_MODULES`/`ECIPOMS_PHP` settings.

## v0.7.2 control and workflow review

Run `auth-ux-v072.cjs`, `inventory-reports-v072.cjs`, `workspace-ux-v072.cjs` and `control-inventory-v072.cjs` with the same environment. The first three execute targeted failure/success state interactions. The inventory/report runner includes a native PHP expiry-filter regression that is also listed in the service report; count it once. The control inventory mounts role-specific workspaces and records controls and option lists; it does not imply that every listed action or state combination was executed. See `docs/qa/v0.7.2` for current evidence and `docs/UI_UX_REVIEW_v0.7.2.md` for the review map.
