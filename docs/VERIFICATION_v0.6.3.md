# Verification — EC-IPOMS v0.6.3 complete fresh package

The release uses the existing revised application. This package adds an isolated fresh Docker/Tailscale identity, completes the direct-cancellation UI correction, uses content hashes for browser assets, and makes generated employee credential storage part of the initialization transaction. It contains no installed customer database or generated account passwords.

## Executed for this source

| Check | Result | What ran |
| --- | --- | --- |
| Fresh initialization | 19/19 | Actual CLI subprocess chain, native PHP 8.4.27/PDO SQLite, unchanged LibraryFactors; 21 invocations including expected refusals |
| Existing showcase-owner behavior | 9/9 | Isolated native account and terminal/PIN regressions |
| Direct unpaid cancellation | 13/13 | Native services and PDO SQLite; owner/Lead/PIN, state/version guards, retained financial history, audit atomicity and closed-day orphan handling |
| Individual terminal/PIN access | 31/31 | Native PHP services on isolated SQLite; injected factors only in this test fixture |
| Cancellation UI | 13/13 | Full production app.js in jsdom with synthetic API responses; includes already-resolved historical requests |
| Asset cache versions | 3/3 | Actual PHP shell output with original and changed asset bytes |
| Fresh shell orchestration | 38/38 | Actual shell with simulated Docker/provider responses |
| Fresh PowerShell orchestration | 37/37 | PowerShell on Linux with simulated Docker/provider responses |
| Fresh PHP configuration | 28/28 | Native PHP with disposable configuration |
| Fresh Compose models | 25/25 | Actual Compose configuration parsing, not a container run |
| Remote Compose models | 28/28 | Actual Compose configuration parsing, not a container run |
| Remote profile preparation | 58/58 | Native PHP/PDO SQLite with disposable configuration |
| Remote launchers | 47/47 | Shell/PowerShell with simulated Docker/Tailscale responses |
| Retained maintenance orchestration | 49/49 | Actual launchers with simulated Docker/backup provider responses |
| Source syntax and structure | 9/9 | 128 PHP files, JavaScript parsing, namespace layout, exact retired placeholders and structural gates |

The deployment suites also record 11 syntax/Caddy checks, five follow-up completion/coexistence assertions and three final updater syntax checks. Some follow-up assertions repeat scenarios after release-label changes; they are not additional independent deployments. See `tests/v063-deployment/summary.json` for exact scope and final source hashes.

## Fresh database content

Before test transactions, the new initializer had no orders, payments, dining sessions, business days or approvals. It prepared 91 supplied menu variants with their supplied prices, three previously authorized pitcher assumptions, 19 flavors, and 101 proposed purchased-ingredient/packaging definitions at zero stock. There are no seeded cooked-rice or bottled-drink examples, no invented deliveries and no recipe stock deductions. User-reported non-VAT status is reflected in customer payment summaries; no registration number was invented.

Generated `demoowner`, `employee1` and `employee2` credentials were exercised in disposable tests. The owner and an individual employee PIN could cancel unpaid pending orders without approval/WebAuthn challenges. An ordinary sale succeeded with zero inventory stock because availability and stock tracking are manual. Test secrets and temporary databases were removed.

## UI inspection

Four static layouts were inspected: the cancellation modal at 800 and 390 pixels, and resolved cancelled-order details at 1000 and 390 pixels. The modal is readable with distinct Keep order/Cancel order actions. The cancelled order shows its original total and states that no payment is recorded and nothing remains to collect. Retained resolved requests open saved details. CSS/JavaScript URLs change with their file hashes.

These are static WeasyPrint renders and DOM tests, not native-browser screenshots. Actual touch, focus, scrolling, browser caching and network behavior remain device checks. The narrow saved-order table retains its existing horizontal scrolling layout.

## Deployment checks that remain

The following were not executed in this verification environment:

- Building/running the complete Docker images against the user's actual MySQL 8.4 volume on their Mac/Windows host.
- Tailscale account sign-in, provider permission, real Funnel routing, DNS/HTTPS issuance or mobile-data reachability.
- A native phone/tablet/browser session, actual PDF download/QR scan, or host sleep/reboot behavior.
- Actual Gmail SMTP authentication, delivery into an inbox and automatic-worker behavior on the user's running host.
- Genuine owner hardware authentication, café tax-registration checks and a target-host backup/restore drill.

The setup guide provides the practical acceptance steps. A configured route is not a reachability test; `mail-check` is not an SMTP connection or delivery test. Earlier versioned evidence in `docs/qa` remains historical and is not presented as a rerun of this source.

Current machine-readable record: `docs/qa/v0.6.3/verification.json`. Current source identity: `source-manifest.json` and `MANIFEST.sha256`. This fresh-install delivery does not reissue or silently reformat the earlier SDD/RTM.
