# Historical v0.5.2 presentation-only patch

**Superseded for the v0.6.0 revision.** Follow [UPDATING_v0.6.0.md](UPDATING_v0.6.0.md). The new release requires additive migration 008 and automatic catalog/payment-summary preparation; the no-migration instructions below apply only to the older presentation patch.

# EC-IPOMS v0.5.2 — presentation update

This is the complete existing system with a cleaner interface. It uses the same `ec-ipoms-clean-demo` Docker project and database as the corrected clean-install package. No database migration or reseed is required for this presentation update.

## What changed

- Normal café branding on sign-in and everyday work screens.
- Removed repeated demo/teacher banners, header badges and menu-card labels.
- Clean display labels for the exact older starter accounts, ingredients and portions. Saved identities, editing fields and audit history are retained.
- **Menu defaults** replaces the former Defense sample setup button. Assumptions are reviewed in its setup dialog and configuration notes.
- **Receipt settings → Load café details** replaces the former Invoice settings / Load defense sample details wording.
- Cleaner staff and customer receipt layouts; one readable **Sample receipt · Not valid for tax** note for an unverified profile. Unverified tax/permit placeholders are omitted from the rendered copy.
- Simulated owner-security status is explained in **Account security / My account**, with **Hardware not verified** in staff enrollment status.
- For newly created profiles only, the receipt prefix starts as `EC`. Existing assigned numbers and saved series keep their original values.
- Updated asset versions make the next page load request the revised CSS and JavaScript.

## If the system is already installed

Use your current project folder and its existing private configuration/database. Do not run fresh installation or seed commands again.

1. Save a copy of your current source folder before replacing source files, especially if you edited them yourself. Your MySQL data lives in its Docker named volume, so a source-folder copy alone is not a database backup.
2. Extract this new ZIP into a separate temporary folder.
3. Copy the complete **app**, **public** and **views** folders from the new `EC-IPOMS` folder into your existing installed project, merging/replacing matching source files. Keep the existing `.env`, `storage`, `vendor` and Docker volumes. The update contains no replacement private credentials.
4. Rebuild from a terminal in the **existing installed project folder** when nobody is taking orders.

For an installation whose remote access has already been prepared:

```sh
sh start-remote.sh --build
```

Windows host:

```powershell
.\start-remote.ps1 -Build
```

If you have completed only the fresh local setup and have not prepared remote access:

```sh
sh start-fresh.sh --build
```

Windows host:

```powershell
.\start-fresh.ps1 -Build
```

Wait for successful service checks and refresh the existing site. The same saved shared address is retained. If a browser still displays cached styling, perform a hard refresh. This process does not run keys, migrations, seed commands, password/PIN resets, or volume deletion.

The files changed for runtime presentation are `app/Modules/InvoiceDocument.php`, `app/Modules/Inventory.php`, `app/Modules/DefenseSetup.php`, `app/Modules/BillingSettings.php`, `app/Tools/Installer.php`, `public/assets/app.js`, `public/assets/app.css`, and `views/shell.php`. Copying the complete folders also retains all their existing supporting files.

### Existing records

The update does not rename database rows or rewrite invoice snapshots. Exact known starter labels are shortened in ordinary display areas; editable fields and original audit/source records retain their saved values. Arbitrary employee names or custom item names are not globally stripped.

An already issued number such as `DEMO-DEFENSE-00000001` remains that exact number. It is not silently renumbered. Existing billing settings also keep their series. For future sample receipts you can select an unused `EC` series through Receipt settings, reviewing the range before saving; issued numbers stay intact.

The `demoowner` username and all current passwords/PINs remain unchanged. A changed visible full name does not create a new account or establish hardware authentication.

## If you have not installed the system yet

Extract this complete ZIP into a new folder and follow `CLEAN_INSTALL.md`. No older archive or add-on is needed. Fresh setup still creates new accounts and matching private keys locally. Do not copy old private configuration into a new installation.

The new default business name/address use the details supplied for Eclissi Cafe and Unlimited Wings. Tax registration remains unverified. After sign-in, import the supplied menu, review Menu defaults and load the café receipt details through the owner screens.

## Status that remains explicit

Changing the presentation does not verify café recipes, stock counts, a government ID, tax registration, hardware owner authentication, SMTP delivery, or public access. The relevant account, receipt, verification and setup screens continue to describe their actual status. Internal development flags, private metadata and audit/source records are retained.

This update does not activate real-business billing or owner credentials. Existing authorization, financial arithmetic, discount review, inventory controls, named diner clocks, receipt access controls and attendance exclusion stay in place.

## Verification

Current checks and limits are recorded in `docs/qa/presentation-verification.json`. Older reports in the archive describe earlier revisions and are retained as historical evidence. Target-host Docker startup, actual Gmail delivery, public connectivity and physical-device use remain deployment checks.
