# Verification — EC-IPOMS v0.7.10

**215 targeted checks passed; 0 failed.** The release gate combines the new search/automatic-inventory scenarios with the maintained inventory, account, password, asset and source checks relevant to the change. See [the complete acceptance summary](qa/v0.7.10/integration/summary.json) for each command, log, artifact and source hash.

## Acceptance result

| Group | Suites | Passed | Failed |
| --- | ---: | ---: | ---: |
| PHP service, CLI integration and login-dispatch scenarios | 7 | 123 | 0 |
| Actual JavaScript module DOM scenarios | 6 | 78 | 0 |
| PHP shell asset-version checks | 1 | 3 | 0 |
| Source structure and syntax | 1 | 9 | 0 |
| Updater shell syntax and console-help contracts | 1 | 2 | 0 |
| **Total** | **16** | **215** | **0** |

Counts represent scenario/check results, not individual assertions. The DOM group includes one actual PHP inventory-filter scenario; that scenario is not separately counted in the seven PHP suites here. The new 12 automatic-inventory and 13 search/login-notice scenarios are included in the totals, not additional to them.

The two new focused suites had already completed successfully against their final files. The consolidated gate verified their recorded source hashes before accepting those results, then ran the maintained suites against the combined release. Its logs identify the two accepted completed runs. A normal invocation without `--reuse-focused` reruns every suite. Runtime and test/helper source did not change during the consolidated gate; packaging requires those same hashes and the evidence-file hashes to match.

## Continuous search and focus

The original defect was reproduced before the edit. The old implementation removed the search input during every keystroke and tried to focus its replacement. Its older focus-only regression did not establish that the actual input remained connected. The [before evidence](qa/v0.7.10/inventory-search-before.json) records the observed failures.

The [new focused DOM suite](qa/v0.7.10/inventory-search-results.json) passes **13 scenarios**, covering:

- Continuous typing and immediate filtering under Owner, Inventory Staff and Inventory Viewer accounts, with the same connected input throughout.
- Editing in the middle, backward selection, pasting and deletion while retaining the caret and selection.
- Returning to stock page one, native search clearing and the explicit **Clear search** action.
- Composition input and its final text without replacing the editable control.
- Successful and failed delayed refreshes respecting the control the user currently focuses.
- Events outside the current inventory workspace, navigation and remounting without duplicate active listeners.
- Owner-only pending-preparation notices through the actual successful-login response; silent successful preparation and non-owner exclusion.

The maintained inventory/report suites also pass after the results-only rendering change. These checks use actual frontend modules with jsdom and synthetic HTTP. They establish DOM identity, events, selection and focus state in that environment; they do not certify a native mobile keyboard, screen reader or rendered browser geometry.

## Automatic classroom inventory

The [automatic suite](qa/v0.7.10/classroom-automatic-results.json) passes **12 grouped scenarios** using actual application services, the normal `prepare-cafe` CLI and the actual POST-login dispatch path with disposable SQLite databases. It covers:

- Preparation without a username argument and explicit automatic provenance in setup/audit records.
- Deferral when no usable owner exists, with no account or opening-stock creation.
- Production, non-demo configuration and saved non-demo billing exclusion.
- Genuine first-owner email registration followed by automatic preparation after successful password sign-in.
- No preparation on employee login, failed login, public reads, stale/revoked authority or inappropriate account scope.
- A valid owner session surviving an injected preparation failure, rollback of partial fixture writes and a successful subsequent retry.
- Reserved-name collisions preserving existing inventory and returning only a nonblocking owner notice during login.
- Exact retention of a pre-existing v0.7.9 manifest and later teacher edits, without restocking or moving dates.
- Shared item IDs and balances across inventory-authorized roles.
- Actual CLI preparation on an existing classroom and an ownerless fresh installation.
- Two concurrent PHP processes committing one fixture and returning the same saved manifest.

The [maintained v0.7.9 sample suite](qa/v0.7.10/classroom-v079-regression-results.json) also passes **20 scenarios** against the final files. It checks initial quantities, expiry and value examples, purchasing/receiving, count review, staff attribution, rollback, replay and retention of existing stock. The manual compatibility command remains functional, although the normal classroom instructions no longer require it.

Normal updater preparation errors propagate to the existing phase-specific failure handling. Only the optional preparation after a successful owner sign-in is nonblocking. These are deliberately different contracts.

## Maintained behavior and source checks

Current logs include the inventory v0.6.0/v0.6.4, owner-access v0.7.3, owner-demo-profile v0.7.3 and password-policy v0.7.8 PHP suites. Frontend checks cover inventory/report v0.7.1/v0.7.2, auth/account v0.7.1/v0.7.2 and password-policy v0.7.8 behavior. Historical JSON evidence is restored after the fresh outputs have been collected in this release's integration directory.

New-password boundary checks retain the classroom requirement: five-character and sixteen-character new passwords are rejected; acceptable six-character and fifteen-character values are accepted subject to the existing blocked-password rules. Existing longer passwords remain valid for login and current-password confirmation. The UI checks cover the corresponding length and matching-password behavior.

Source checks include PHP syntax for **178 files**, all public JavaScript syntax and structural checks. The actual PHP shell's content-based asset URLs are verified, and the two changed module imports are versioned for v0.7.10. The updater shell passes `sh -n`, and console help retains both normal preparation and the manual compatibility command.

## Preservation and package integrity

The [runtime delta](qa/v0.7.10/runtime-delta.json) compares **205 runtime files** with the delivered v0.7.9 baseline: **11 changed, 194 byte-identical, none added or removed**. The changes are the version, automatic-preparation wiring/loader, three frontend files, Composer test registration and message-only guide references in the two updater scripts.

Database migrations, sample definitions, stylesheets, the supplied QR and corrected course SDD are unchanged. The SDD keeps the supplied formatting and clickable Table of Contents; the separate v0.7.10 note documents this release's behavior.

The [package checks](qa/v0.7.10/packaging-checks.json) require current guide files and relative links, exact tested source, private-file exclusions and matching runtime/evidence hashes. The complete ZIP includes source and documentation, with per-file SHA-256 manifests. Packaging verifies the ZIP CRC, every archived file's bytes and every manifest entry before producing its separate receipt. Real `.env`, runtime storage, database backups and installed dependencies are excluded.

## Reproduce the acceptance gate

Use a development environment with PHP 8.4 and the required extensions plus PDO SQLite, Python 3, Node and jsdom. Run from the release's source directory, substituting the actual executable/module paths:

```sh
python3 tools/verify_release_v0710.py \
  --php /absolute/path/to/php \
  --dom-modules /absolute/path/to/node_modules
```

The runner uses disposable fixtures. It does not require a configured café database or contact the deployed site. Preserve the existing host's private configuration separately from this source-only verification environment.

## Host acceptance still required

This work has not operated the user's Mac, applied the update to the deployed URL, started real Docker services, tested MySQL concurrency, delivered real email, transferred money or pushed to GitHub. Native Windows execution is also outside this run. Earlier versioned visual and broader workflow evidence remains historical.

After applying the update, test continuous Stock search in the intended laptop/tablet browser, verify existing sample edits and authorized account visibility, and confirm the normal deployment and mail worker work on the host. Use the [teacher walkthrough](TEACHER_WALKTHROUGH_v0.7.10.md) to record actual classroom outcomes; automated checks do not pre-mark those exercises as passed.
