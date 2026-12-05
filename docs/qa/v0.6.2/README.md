# Current v0.6.2 evidence

Start with `verification.json` and `current-verification-index.json`. The latter lists 37 distinct executed suites, their individual counts, actual runtime scopes and evidence-file hashes. Paths in that index are relative to the EC-IPOMS project root.

The `evidence` directory retains final per-suite outputs and logs. `superseded-parent-batch.json` is explicitly an earlier batch with three failures; final passing individual reruns supersede those entries. Aggregate group files are supporting references only and must not be added to suite counts. The receiving suite shared by the parent and inventory groups appears once.

`release-source-check-results.json` separately records 126 native PHP syntax checks, both frontend JavaScript syntax checks, 19 unchanged protected files and migration 009 SQL text parity. The source manifest supplies the current runtime fingerprint. Syntax, static rendered views and domain assertions use different units and are not combined into a grand total.

The 14 final visual views are static WeasyPrint renders of actual jsdom DOM/CSS snapshots. Chromium launch was blocked; no native browser or physical device test is claimed. No live Docker daemon, target MySQL, native Windows, SMTP/inbox delivery, remote provider deployment or physical owner hardware was tested here.

Earlier version folders and top-level result files are retained historical evidence. They do not establish current browser, MySQL or retired POS Controls behavior. See `../../VERIFICATION_v0.6.2.md` for the full explanation and remaining deployment checks.
