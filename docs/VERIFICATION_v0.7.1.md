# EC-IPOMS v0.7.1 — verification record

Recorded on **25 November 2026, Asia/Manila**. The current acceptance checks passed against the source included in this release. This record distinguishes executable service and frontend checks from the target-host and rendered-device checks that were not available in the preparation environment.

## Current acceptance results

| Check | Result | What was exercised |
| --- | --- | --- |
| PHP services | **198 passed, 0 failed** | Accounts, first-owner installation, inventory, reports, table service, role boundaries, original v0.6.3 upgrade, compatible inventory regressions, saved remote configuration and the supplied QR |
| Frontend DOM interactions | **74 passed, 0 failed** | 19 baseline contracts, 16 account/staff checks, 13 inventory/report checks and 26 workspace/payment/navigation checks |
| Shell updater orchestration | **32 passed, 0 failed** | Actual shell updater and PHP profile/backup helpers with a mocked Docker adapter, mocked `mysqldump`, private-file fixtures and injected failures |
| CSV exports | **2 passed, 0 failed** | Complete rows and sections, generation/filter metadata, quantity labels, historical/current stock distinctions and formula-injection handling |
| Source checks | **9 passed, 0 failed** | Syntax and release-source contracts, including lint of 147 PHP files and syntax checks of the public JavaScript modules |
| Existing database files | **12 of 12 byte-identical** | The schema and migration PHP files were compared with the previous v0.7.0 archive; no existing migration was rewritten |
| Shell syntax | **11 files passed** | All included shell scripts were checked with `sh -n` |
| Supplied QR asset | **Exact bytes retained** | The bundled image matches the attachment, decodes locally and has a valid payload checksum |
| Imported frontend modules | **5 of 5 match v0.7.1** | Static module imports carry the current release query string; direct page asset URLs continue to use content hashes |

The PHP suites used PHP 8.4.27 and native PDO SQLite fixtures. They execute application services and migrations, but they do not establish target MySQL concurrency behavior or a real HTTP deployment. The DOM checks execute the actual frontend modules with fresh PHP-generated synthetic responses; they do not render pixels or exercise a real browser network session. Frontend checks were rerun after the final module-cache change, and their recorded source digests were checked against the packaged source.

The 198 service checks comprise accounts 32, installation/mail-worker 9, current inventory 13, reports 15, table service 12, roles 15, original-installation upgrade 7, compatible inventory 24, saved remote profile preservation 58, and payment QR 13.

## Payment QR evidence

The image is included at `config/payment-qr/eclissi-receive-money.webp`. It is **61,858 bytes**, **497 × 493 pixels**, with SHA-256:

```text
d626925442e3f20eee70690158d6ef734749febafe76bdd69f520508acde818f
```

The original image was copied without re-encoding, resizing, redrawing or changing its payload. A local image-analysis variant allowed the installed decoder to read the supplied QR; that analysis variant is not the delivered image. The decoded payload's checksum was valid, its masked recipient label was `AN****Y CA*L C.`, and it contained no fixed payment amount. The application therefore displays the checkout amount separately. The full payload and payment identifiers are not included in this report.

Service checks cover bundled-default behavior, saved-image precedence, version-zero editing, persistent removal, legacy recorded removal, owner authorization and actor attribution. Frontend checks cover enlarging the QR while retaining the payment draft and returning focus after closing it.

**A successful local decode does not verify the receiving account, current provider acceptance, a physical camera scan or actual payment receipt.** Those checks remain on the owner's device. Staff still need to verify receipt in the receiving account and enter the transaction reference before confirming collection.

## Interface review and its limits

The [UI/UX review](UI_UX_REVIEW_v0.7.1.md) records coverage of 23 application areas. It includes main-screen mounting, labeled controls, unique element IDs, role scope, validation, loading states, error recovery, draft retention, keyboard focus and responsive CSS. Six role workspaces and sixteen main owner screens were covered by the frontend checks.

A rendered review was attempted. The installed Chromium launcher had no executable browser at its target location. The supported cloud browser could not connect to the local preview, and further observation of its error page was blocked by browser policy. That route was stopped. **No desktop, tablet or phone screenshots were inspected in a working browser**, and no pixel-perfect or physical-device claim is made.

Use the after-update checklist in the UI/UX review to confirm wrapping, portrait/landscape layouts, touch targets, on-screen-keyboard behavior, QR scanning and print pagination on the intended counter and kitchen devices.

## Updater scope

The shell checks exercised existing-installation detection, saved LAN/remote profiles, legacy retired-controls markers, original tunnel-state identity, writer shutdown, backup transfer/digest checks, target-release binding, migration orchestration, restart failures and preservation of private files. The `mysqldump` command was represented by a fixture executable. The tests did not run a Docker engine or restore an actual MySQL database.

An initial attempt to run both shell and PowerShell modes stopped because PowerShell was not installed. That attempt is retained as `qa/v0.7.1/upgrade-unavailable-powershell.log`. The accepted rerun explicitly selected shell mode and passed all 32 checks; PowerShell is not reported as tested.

The [update guide](../UPDATING_v0.7.1.md) uses the user's existing Mac folder, Docker project and saved address. It explains the source/configuration copy, read-only preflight, updater-created SQL backup, completion indicators and recovery boundaries. No fresh setup, replacement owner or database-volume deletion is part of that procedure.

## Checks still required on the actual installation

- Docker/MySQL startup, target-host migration, concurrency and an isolated SQL-backup restore drill.
- Native macOS execution; native Windows PowerShell/NTFS execution if the Windows procedure is used.
- Rendered desktop/tablet/mobile layouts, physical input behavior, printing and camera scanning.
- Delivery into a real mailbox through the configured SMTP worker and correct opening of its five-minute links.
- Existing Tailscale address reachability from another internet connection.
- The intended receiving account, live QR acceptance and actual receipt verification.

The release contains complete source and an update procedure. It has not been installed on the user's live host by this preparation work. No staff were contacted, no live mail was sent, and no real payment was performed.

## Evidence and package identity

- [Machine-readable verification](qa/v0.7.1/verification.json)
- [Service results](qa/v0.7.1/service-results.json)
- [Final frontend/source execution status](qa/v0.7.1/final-checks.json)
- [Updater results](qa/v0.7.1/upgrade-orchestration.json)
- [Supplied QR evidence](qa/v0.7.1/supplied-qr.json)
- [Migration, shell and QR integrity checks](qa/v0.7.1/packaging-checks.json)
- [Source manifest](../source-manifest.json) and [file checksums](../MANIFEST.sha256)
- [Test commands and historical-suite notes](TESTING.md)

Current test result files also reside in `tests/`, with execution logs in `docs/qa/v0.7.1/`. The runtime fingerprint recorded in `RELEASE.json`, `source-manifest.json` and `qa/v0.7.1/verification.json` identifies the same runtime source. The manifest describes its exact hashing format and file list; `MANIFEST.sha256` covers the release files, including the source manifest.

Historical test reports are preserved for provenance. They are not current acceptance evidence. In particular, the previous v0.7.0 run of the legacy inventory-v0.6.2 suite recorded 16/24; it was not rerun or counted as a current gate. The current compatible inventory suite passed 24/24. See `TESTING.md` for the differences in historical assumptions rather than interpreting the current results as a claim that every historical suite passed.
