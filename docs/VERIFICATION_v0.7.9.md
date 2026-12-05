# Verification — EC-IPOMS v0.7.9

This release's acceptance checks focus on the new classroom inventory loader, its local launcher and the inventory/owner workflows used in the teacher walkthrough. The complete machine-readable run and exact source hashes are in [integration/summary.json](qa/v0.7.9/integration/summary.json).

## Acceptance result

All **142 checks passed; 0 failed** in the final unchanged-source run:

| Group | Passed | Failed |
| --- | ---: | ---: |
| Six PHP service suites, including 20 new classroom scenarios | 111 | 0 |
| Classroom launcher checks with simulated Docker | 20 | 0 |
| Source structure and syntax | 9 | 0 |
| Console help and shell syntax | 2 | 0 |

The runtime source did not change during the run. The 111 service checks include the new 20; they are not additional to that total.

## New classroom inventory integration

**20 scenarios passed; 0 failed.** The suite uses actual application services with a disposable PDO SQLite database and a controlled Manila clock. See [classroom-inventory-results.json](qa/v0.7.9/classroom-inventory-results.json).

It verifies the following behavior:

- Seven Sample items, two fictional suppliers, nine batches and two purchasing examples are created with the documented stock and quantities.
- Supported batch value totals ₱2,870; the expired opening count remains explicitly uncosted.
- Dates follow the first Manila load date, including the seven-day expiry-warning boundary.
- Earliest-expiry stock is used first. Expired usage and newly receiving expired stock are rejected; recording waste works.
- Submitted requests do not add incoming stock until approval. Partial deliveries, completing the balance and rejection of over-receiving work correctly.
- Physical counts remain observations until review; the applied variance is exact.
- Stock, batch, purchasing, count and audit records identify the selected existing owner. Reports include sample expiry, quantities and staff attribution.
- Existing inventory, the unallocated Sugar balance, supplier details and account identities remain unchanged. No customer orders or emails are created.
- Production configuration, non-demo billing, missing acknowledgment and unusable/non-owner accounts are refused without side effects. Inventory Viewers cannot modify the samples.
- Reserved sample-name collisions refuse the whole operation. An injected failure after stock creation rolls back all preceding changes; a subsequent retry succeeds.
- Repeating the loader after teacher edits, usage, waste and delivery completion changes no application rows. It preserves the original manifest and dates even after the clock advances nine days.

## Relevant regressions and launcher checks

The acceptance runner also executes the existing inventory v0.6.0/v0.6.4, owner-access v0.7.3, owner-demo-profile v0.7.3 and password-policy v0.7.8 suites. Their new logs and any fresh artifacts are collected under [the current integration directory](qa/v0.7.9/integration/summary.json); historical test results are restored afterward.

The classroom launcher is exercised with simulated Docker dispatch and actual private-profile validation. Its checks cover explicit acknowledgment, exact project selection, missing or ambiguous app containers, source/running-version mismatch, a failed console command, and preservation of other installations. These tests do not start real containers.

The source gate checks PHP and JavaScript syntax and established application structure. The console-help contract and POSIX shell syntax are checked separately. The package builder verifies that **only three existing runtime files changed** (`VERSION`, CLI registration and Composer test registration) and **three runtime files were added** (the loader class, sample data and local launcher). All other runtime source is preserved from v0.7.8, including frontend files, database migrations, normal inventory/owner services and the payment QR.

## Reproduce the acceptance run

Use PHP 8.4 with the project's required extensions and PDO SQLite for fixtures, Python and Node. From the source root:

```sh
python3 tools/verify_release_v079.py --php /absolute/path/to/php
```

This runs disposable tests; it does not load samples into the café. To rebuild a complete source archive from a successful unchanged run:

```sh
python3 tools/package_release_v079.py --output /absolute/path/outside-project/EC-IPOMS_v0.7.9_Complete.zip
```

Packaging rechecks all evidence hashes, the allowed runtime changes, current guide links, private-file exclusions, ZIP contents and checksum manifests. [runtime-delta.json](qa/v0.7.9/runtime-delta.json) and [packaging-checks.json](qa/v0.7.9/packaging-checks.json) record those checks.

## What remains a host acceptance check

The checks above do not operate the hosting Mac, run a MySQL concurrency test, connect to a real SMTP server, deliver the teacher's email or change the deployed website. They do not verify native phone/tablet rendering. The frontend is unchanged from v0.7.8; the earlier [interface audit](AUDIT_v0.7.8.md) remains historical evidence with its original limits.

After applying the update, use [Teacher walkthrough](TEACHER_WALKTHROUGH_v0.7.9.md) to verify that the selected installation opens, the real email link arrives, owner creation succeeds, and the samples load under the intended account. A successful queue entry alone is not proof of inbox delivery. No GitHub push was performed by this release work.
