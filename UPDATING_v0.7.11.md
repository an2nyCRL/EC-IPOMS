# Update your existing EC-IPOMS installation to v0.7.11

Use the existing MacBook installation at **`~/Documents/EC-IPOMS-v0.6.3`**. Keep that folder name, its private configuration, and its Docker project **`ec-ipoms-fresh-063`**. The folder can contain v0.7.0, v0.7.1, v0.7.2, v0.7.3, v0.7.4, v0.7.5, v0.7.6, v0.7.7, v0.7.8, v0.7.9 or v0.7.10 even though its name still says v0.6.3.

This guide updates the completed v0.6.3, v0.7.0, v0.7.1, v0.7.2, v0.7.3, v0.7.4, v0.7.5, v0.7.6, v0.7.7, v0.7.8, v0.7.9 or v0.7.10 fresh-stack installation, and permits a reviewed rerun of v0.7.11. It supports its saved LAN profile or existing Tailscale Funnel profile. Your saved `.ts.net` address is read from the private profile; you do not need to type or replace it.

**This is an update, so keep using your existing owner and employee accounts. Do not run `setup-fresh`, `keys`, `configure-owner`, `seed-demo`, `seed-demo-owner`, or `prepare-cafe --fresh=1` on this installation. Do not rename the Docker project or delete its volumes.**

## What the updater does

| Stage | Expected behavior |
| --- | --- |
| Before downtime | Checks the existing project, database volume, saved profiles and keys; builds the updated images; checks migrations and unfinished operations. Remote installs also require the existing tunnel container on its original state volume. |
| Backup | Stops application and mail writers, retires any existing v0.7.5 SMS worker and old control services, copies the private configuration, and creates a SQL dump from the existing database container. It verifies the transferred dump's SHA-256 and completion footer. |
| Update | Applies missing additive migrations through `014_sms_verification`, prepares the supplied menu and classroom samples without resetting existing data, and verifies the audit chain. |
| Restart | Recreates the app, mail worker and proxy using the saved profile. It retains the database container, database volume, tunnel container and tunnel-state volume. |
| Completion | Prints the saved address and backup directory. Records `"release": "0.7.11"` in the backup's `UPGRADE_COMPLETED.json`. |

This v0.7.11 update adds an explicit teacher-account setup command with one documented classroom login for every role. After the update completes, use the teacher-account step below to enable those six public demo credentials. Ordinary updates and sign-ins do not create the teacher accounts. The continuous Inventory → Stock search and automatic classroom samples from v0.7.10 remain in place. The normal updater prepares the samples when a usable Business Owner already exists. A new empty classroom installation prepares them on the first successful Business Owner sign-in. No sample-loading command or owner username is needed. The same v0.7.9 load marker is retained, so already-loaded samples and teacher edits are preserved without duplication. New passwords must contain **6–15 characters**, as required for this classroom project. Existing longer passwords still work for sign-in and current-password confirmation. No schema migration is added by this release. The email-only behavior introduced in v0.7.6 remains: SMS is removed from registration, password recovery, account settings and active deployment. These flows use email links. An existing SMS provider file is no longer loaded, and no SMS setup is needed. The updater locates an old SMS container by the exact saved project/service labels, disables its restart policy and stops it before backup/migration. Its data and private files are preserved.

Migration `014_sms_verification` is retained unchanged for installations that already applied v0.7.5. It may create inert compatibility tables on earlier installations; keeping migration history consistent avoids an unsafe rollback. It does not enable SMS. Existing owners, employee accounts, email links and saved operational records remain in place. The interface retains the existing design and the v0.7.10 search fix. Inventory search updates its results while retaining the actual search field. Frontend files and stylesheets are unchanged by v0.7.11.

For owner creation and fictional inventory, follow [Teacher walkthrough](docs/TEACHER_WALKTHROUGH_v0.7.11.md). First-owner creation is available on an unclaimed installation. Once genuine first-owner registration is complete, an existing owner can invite another owner. Public employee registration does not grant administrator access.

On an installation with completed genuine first-owner registration, Business Owners can open **Staff access → Owners** to invite another owner, revoke an unaccepted invitation, remove owner access, or deactivate an owner account. A different usable active owner must remain. Every accepted invitation and removal is recorded with the executing staff identity. An older installation created with the original `demoowner` seed may still request first-owner setup for these actions. Teacher-account preparation preserves that existing setup state; demonstrate owner invitations and removal in the separate owner demo after its real first owner registers.

For the teacher’s presentation, use [the separate owner demo](docs/OWNER_DEMO_v0.7.11.md). Do not delete the current owner or reopen first-owner setup in the live café. The demo can run from a separate working copy before this live update. Keep the extracted Downloads release clean; a demo that has already run contains its own `storage` directory and is not a safe update-source folder.

The v0.7.2 Unli portion rules remain: tap a flavor for 3 pieces, choose 2 distinct first-serving flavors per diner, and use at most two 3-piece refill portions per selected eligible diner. Historical paid and prepared batches are preserved.

The supplied GCash image is available when no QR setting has been saved. An owner-uploaded QR remains in use, and an explicit saved removal is respected. There is no QR import command to run during the update.

After a successful update, reload each open POS tab. If a tab still shows the old layout, use **Command–Shift–R** in Chrome on the Mac, or close and reopen the tab in Safari. The application retains its content-based asset versions and the corrected v0.7.10 JavaScript imports.

## MacBook: step by step

Run these steps on the Mac that already hosts EC-IPOMS, using the same macOS account and Docker Desktop installation. The commands use the previously saved folder location. If you moved the installation, substitute its actual existing location; do not create a new empty folder to satisfy a check.

### 1. Finish café work and check the current installation

In the current app, finish or cancel unpaid orders, complete kitchen and refill work, settle remaining charges, release dining groups and occupied table visits, and close the business day. Ask staff to stop using the system for the update.

Open Docker Desktop and wait until its engine is running. Open Terminal:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
pwd
docker compose version
```

The first command must enter your **existing** installation. `pwd` should end with `/Documents/EC-IPOMS-v0.6.3`. Docker Compose should print a version.

If the existing remote system is already running, inspect it:

```sh
sh start-remote.sh --status
```

If it is simply stopped and **no previous upgrade was interrupted**, use your normal startup command before proceeding:

```sh
sh start-remote.sh
```

For an installation that has never had remote access configured, use `sh start-fresh.sh --status` or `sh start-fresh.sh` instead. Do not switch a saved remote installation to a new LAN setup. If a previous upgrade failed after stopping writers, use the recovery section below before starting anything.

### 2. Extract the new release separately

Download and extract the latest v0.7.11 source ZIP into Downloads. If an older `EC-IPOMS-v0.7.11` folder is already there, rename that older extracted folder first; do not merge two downloads or use a folder that has already run the app. The newly extracted source directory used below is:

```text
~/Downloads/EC-IPOMS-v0.7.11
```

It must contain `VERSION`, `upgrade-system.sh`, `app`, `public`, `database`, and `deploy`. If Archive Utility created an extra enclosing folder, use the inner directory containing those files. Do not drag the new folder over the existing installation in Finder or choose Replace for the whole installation folder.

### 3. Back up the old source and copy the new source into the existing folder

Paste this complete block into Terminal. It stops on an error, checks both locations, makes a separate private copy of the old source/configuration, and overlays the release source. The complete ZIP excludes private/runtime files; the block checks those exclusions before using `ditto` to merge source. It preserves the existing `.env`, `storage`, installed host dependencies, and Git metadata.

```sh
(
  set -eu
  ECIPOMS_EXISTING="$HOME/Documents/EC-IPOMS-v0.6.3"
  ECIPOMS_RELEASE="$HOME/Downloads/EC-IPOMS-v0.7.11"
  ECIPOMS_COPY="$HOME/Documents/EC-IPOMS-backups/before-v0.7.11-$(date -u '+%Y%m%dT%H%M%SZ')"

  test -d "$ECIPOMS_EXISTING/storage/private"
  test -f "$ECIPOMS_EXISTING/.env"
  test -f "$ECIPOMS_EXISTING/storage/private/fresh-install.complete"
  test -f "$ECIPOMS_RELEASE/upgrade-system.sh"
  test -f "$ECIPOMS_RELEASE/deploy/upgrade/host-files.php"
  test -f "$ECIPOMS_RELEASE/docs/GITHUB_UPLOAD_v0.7.11.md"
  test -f "$ECIPOMS_RELEASE/docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx"
  test "$(cat "$ECIPOMS_RELEASE/VERSION")" = '0.7.11'
  case "$(cat "$ECIPOMS_EXISTING/VERSION")" in
    0.6.3|0.7.0|0.7.1|0.7.2|0.7.3|0.7.4|0.7.5|0.7.6|0.7.7|0.7.8|0.7.9|0.7.10|0.7.11) ;;
    *) printf '%s\n' 'Review the existing release before copying; this block will not perform a downgrade or an unknown-version update.' >&2; exit 1 ;;
  esac
  command -v ditto >/dev/null
  for ECIPOMS_PRIVATE_PATH in .env storage vendor .git; do
    test ! -e "$ECIPOMS_RELEASE/$ECIPOMS_PRIVATE_PATH"
    test ! -L "$ECIPOMS_RELEASE/$ECIPOMS_PRIVATE_PATH"
  done

  umask 077
  mkdir -p "$HOME/Documents/EC-IPOMS-backups"
  mkdir -m 700 "$ECIPOMS_COPY"
  ditto "$ECIPOMS_EXISTING" "$ECIPOMS_COPY/source-before"

  ditto "$ECIPOMS_RELEASE" "$ECIPOMS_EXISTING"

  test "$(cat "$ECIPOMS_EXISTING/VERSION")" = '0.7.11'
  printf '\nSource overlay finished. Previous source/configuration: %s/source-before\n' "$ECIPOMS_COPY"
)
```

**Expected:** the last line says `Source overlay finished` and prints the previous-source backup location. Save that location. If the block exits before that line, stop and correct the failed path, permission, copy, or free-space check before continuing.

`ditto` merges the extracted release contents into the existing folder. It does not remove destination-only files. The checks above require a clean release with no `.env`, `storage`, `vendor`, or `.git` entry before copying, so it cannot overwrite those paths from an extracted release. Use the complete release ZIP, not a working folder that already contains somebody else’s configuration. Apple’s [ditto manual](https://keith.github.io/xcode-man-pages/ditto.1.html) describes its existing-directory merge behavior.

The previous-source copy contains private configuration. Keep it private. It is **not** a MySQL database backup: the database lives in its existing Docker volume. The updater creates the separate SQL backup in step 5.

### 4. Run the preflight

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh upgrade-system.sh --check
```

**Expected:** the updater identifies the saved `remote` profile for your Funnel installation, builds the app images, validates saved profiles, and finishes with:

```text
Read-only checks passed. Services, accounts, profiles and database contents were not changed.
```

The check creates build images and a temporary upgrade lock, but it does not stop the running services or migrate, reset, or reseed the database. Image builds need the host's normal access to Docker images and Composer dependencies.

If it reports an open day, pending order, dining group, table visit or kitchen ticket, resolve that item in the current application, then run `--check` again. If it reports changed keys, a missing volume or inconsistent saved profiles, stop and review the reported mismatch; generating new keys would make the existing encrypted records unreadable.

### 5. Apply the update

When preflight succeeds and everyone has stopped using the app:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh upgrade-system.sh
```

Keep the Terminal window open, Docker running and the Mac awake until completion. The app is unavailable while writers are stopped. The updater repeats its checks, creates a new backup, applies missing migrations, prepares the supplied menu, checks the audit chain and recreates the app/mail/proxy services.

**Expected final lines:**

```text
Updated v0.7.11 at the existing address: https://YOUR-SAVED-HOST.ts.net
Private database and configuration backup: storage/private/upgrade-backups/RUN-ID
```

The real output contains your saved hostname and a timestamped run ID. `YOUR-SAVED-HOST` and `RUN-ID` above are examples, not values to enter. A LAN installation instead prints its saved HTTPS address and port.

Each successful backup directory contains:

- `database.sql` and `database.sha256` — the database dump and its copy-integrity digest.
- `configuration/.env` and `configuration/storage/private/...` — the saved private files.
- `manifest.json` — the profile, target release and private-file hashes.
- `BACKUP_VERIFIED.json` — confirms dump transfer and private-file consistency.
- `UPGRADE_COMPLETED.json` — confirms that this updater reached completion for the recorded release.

Copy the printed backup directory and your previous-source backup to protected off-device storage. Keep their relationship clear: the SQL/configuration snapshot and matching pre-update source are needed together for a rollback. A successful SHA-256 check is not a database restore drill.

### 6. Open the same address and check the result

Open the same saved `.ts.net` address in your browser. On the Mac, reload with **Command–Shift–R**; on a phone/tablet, close the old tab and open the same address again if it still shows the previous interface.

Sign in with an existing owner account. The update does not create a replacement owner, reset your password, or require first-owner registration.

Check these items before reopening the café:

1. Existing orders, receipts, staff accounts, tables and inventory balances are present.
2. Receipt settings and GCash QR still open, and employees retain their roles. On an installation with completed genuine first-owner registration, **Staff access → Owners** lists existing owners and protects the last usable owner. If an original `demoowner` showcase requests first-owner setup there, use the separate registered owner demo for invitation/removal tests; keep the existing showcase setup state intact.
3. GCash QR shows the supplied image if no saved override exists. If you had uploaded a different QR, that saved image remains. An earlier recorded removal also remains removed. The supplied image includes its masked recipient label. Scan the displayed QR with GCash and verify the recipient before using it with customers; edit the label through QR settings if needed.
4. Review the redesigned interface on the laptop and intended tablet: navigation shows the current page with a red side marker, tabs have a clear underline, forms show readable labels and consistent errors, and the current order remains reachable. Check tables, orders, kitchen, inventory and reports for stale styles, clipped content or missing controls. In a test order, selecting one Unli flavor shows 3 pieces and selecting a second completes a one-person first serving. For a group, check the “Use these 2 flavors for everyone” shortcut.
5. Kitchen screens show their latest update time and a clear warning if live updates fail. Closing figures can be refreshed without erasing a physical cash count; the refreshed figures require a new confirmation.
6. A real registration or password-reset request reaches the intended inbox when the existing mail worker is configured for SMTP. Links expire five minutes after request. The updater preserves mail settings; its success message does not prove inbox delivery.
7. Registration, reset, owner creation and password change show **6–15 characters**. Check the boundary examples in the verification guide on the separate evaluation installation; do not change the existing owner password just to test a boundary.
8. A browser on another internet connection can open the saved address and sign in. The updater preserves the tunnel but does not test external reachability.
9. In **Inventory → Stock**, type several letters continuously, edit in the middle, and clear the search. The input should stay focused. Search **Sample** and confirm the existing sample quantities or the newly prepared sample records.

To inspect the saved remote services after a successful update:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh start-remote.sh --status
```

For everyday startup after this successful update, continue using `sh start-remote.sh`. Keep the host Mac, Docker and internet connection running while other devices use the app.

## Check the automatically prepared classroom inventory

The samples are now part of classroom preparation. You do not run a separate loader or choose an owner username. The existing shared inventory is available to Business Owners, Lead Operators, Inventory Staff and Inventory Viewers according to their permissions. A username in the old loader identified the recorded operator; it never restricted the stock to that person's account.

After the update, sign in and open **Inventory → Stock**. Search for **Sample**. Keep typing a whole phrase, edit it in the middle, and clear it: the search field should remain focused and retain the caret while results change.

A first sample load adds seven Sample items, two fictional suppliers, nine batches and two purchase orders. If you already loaded v0.7.9, the update keeps those records, expiry dates and all later stock/purchasing changes. It does not refill stock or reset exercises. Sample activity is included in this database's reports.

On a new owner demo, setup still creates no account or opening stock. After the intended owner completes email registration and signs in, classroom stock is prepared automatically. The first owner's normal account creation and five-minute email link are unchanged.

Automatic samples are restricted to development/demo installations and a saved demo billing profile. Production and real-billing installations are skipped. If preparation fails during an owner sign-in, existing inventory remains intact and the owner receives a short notice. The next owner sign-in can retry after the setup issue is resolved. If the updater itself reports a preparation error, follow the phase-specific recovery instructions below before restarting services. Account creation and a successful sign-in are not undone by a sample-data failure.

Use [Teacher walkthrough](docs/TEACHER_WALKTHROUGH_v0.7.11.md) for the sample quantities and exercises, [User guide](docs/USER_GUIDE_v0.7.11.md) for each role, and the README's teacher checklist for the broader presentation.

## Prepare the six teacher accounts on the Mac

After the normal update has completed successfully and the existing app is running, create the dedicated role accounts:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-teacher-accounts.sh
```

This command is the explicit step that enables the published teaching credentials. It selects the saved existing classroom project; no owner username, existing password, email delivery or account approval prompt is required. It requires a development/demo installation, demo billing and an already usable owner. It cannot claim the first owner of an empty installation.

First creation reports `status: created` and the six account identities with their initial passwords. The [teacher account guide](docs/TEACHER_ACCOUNTS_v0.7.11.md) and repository README contain the same published usernames and initial passwords. The new owner login is `teacherowner`; your original `demoowner` and its password remain intact. The other roles are Lead Operator, Cashier, Kitchen Staff, Inventory Staff and Inventory Viewer.

Repeating the command reports `status: existing`, or `status: disabled` when all six are inactive. It lists each current username, role and status, plus `password_status: original` or `changed`, and prints no passwords. `original` confirms that the documented initial password still matches; an inactive account still cannot sign in. Existing passwords, profile edits, roles and inactive accounts are preserved. Reserved usernames or emails already belonging to another account cause the whole setup to stop without adopting or overwriting that account.

These are preapproved synthetic classroom accounts. Their placeholder email addresses do not receive real mail. Test registration, verification and forgotten-password delivery using a separate account registered with a real mailbox. Sharing a role login records that account's identity; individual attribution requires individual accounts.

For a separate owner demo created from this release, finish the first owner's real email registration and password sign-in before running the same launcher with `--owner-demo` and, for a named demo, `--name NAME`. See the teacher account guide for the exact command. An older running demo image must not be confused with the updated main café; the launcher checks its version and selected project.

After the evaluation, the dedicated accounts can be disabled while keeping their history:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-teacher-accounts.sh --disable
```

Another usable owner outside the six teacher accounts must remain. This command revokes their active access and preserves their historical records. A later setup run does not reactivate them; an authorized owner can explicitly manage their status through Staff access. The public demo accounts are also blocked from authentication and operational access if the installation or saved billing is changed out of demonstration mode.

## Windows alternative

Use the Windows machine that already hosts the same completed Docker installation. Open Docker Desktop with Linux containers, finish café work, and use the existing saved profile. The examples assume the live folder is `Documents\EC-IPOMS-v0.6.3` and the extracted release is `Downloads\EC-IPOMS-v0.7.11`. Change those two paths if your existing installation is elsewhere.

Run the following in PowerShell. The source copy uses Robocopy without `/MIR` or `/PURGE`, excludes private/runtime files, and checks Robocopy's exit status. Microsoft documents that exit codes **8 or greater** indicate a copy failure; codes below 8 do not by themselves indicate failure. See [Robocopy documentation](https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/robocopy).

```powershell
$ErrorActionPreference = 'Stop'
$EcipomsDocuments = [Environment]::GetFolderPath('MyDocuments')
$EcipomsLive = Join-Path $EcipomsDocuments 'EC-IPOMS-v0.6.3'
$EcipomsRelease = Join-Path $env:USERPROFILE 'Downloads\EC-IPOMS-v0.7.11'
$EcipomsBackup = Join-Path $EcipomsDocuments ('EC-IPOMS-backups\before-v0.7.11-' + (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ'))

foreach ($EcipomsRequired in @(
    (Join-Path $EcipomsLive '.env'),
    (Join-Path $EcipomsLive 'storage\private\fresh-install.complete'),
    (Join-Path $EcipomsRelease 'upgrade-system.ps1'),
    (Join-Path $EcipomsRelease 'deploy\upgrade\host-files.php')
)) {
    if (-not (Test-Path -LiteralPath $EcipomsRequired -PathType Leaf)) {
        throw "Missing required file: $EcipomsRequired"
    }
}
if ((Get-Content -LiteralPath (Join-Path $EcipomsRelease 'VERSION') -Raw).Trim() -ne '0.7.11') {
    throw 'The extracted source is not v0.7.11.'
}
$EcipomsCurrentVersion = (Get-Content -LiteralPath (Join-Path $EcipomsLive 'VERSION') -Raw).Trim()
if ($EcipomsCurrentVersion -notin @('0.6.3', '0.7.0', '0.7.1', '0.7.2', '0.7.3', '0.7.4', '0.7.5', '0.7.6', '0.7.7', '0.7.8', '0.7.9', '0.7.10', '0.7.11')) {
    throw 'Review the existing release before copying; no downgrade or unknown-version update is permitted by this block.'
}
if (Test-Path -LiteralPath $EcipomsBackup) { throw 'Backup directory already exists; retain it and choose a new timestamp.' }
New-Item -ItemType Directory -Path $EcipomsBackup | Out-Null

& robocopy $EcipomsLive (Join-Path $EcipomsBackup 'source-before') /E /COPY:DATS /DCOPY:DAT /R:1 /W:1 /XJ
if ($LASTEXITCODE -ge 8) { throw 'Previous-source backup failed. No source overlay should continue.' }

& robocopy $EcipomsRelease $EcipomsLive /E /COPY:DAT /DCOPY:DAT /IS /IT /R:1 /W:1 /XJ /XD storage vendor .git /XF .env
if ($LASTEXITCODE -ge 8) { throw 'Source overlay failed. Correct it before running the updater.' }
if ((Get-Content -LiteralPath (Join-Path $EcipomsLive 'VERSION') -Raw).Trim() -ne '0.7.11') {
    throw 'The source overlay did not finish with the expected VERSION.'
}
Write-Output "Source overlay finished. Previous source/configuration: $EcipomsBackup\source-before"
Set-Location -LiteralPath $EcipomsLive
```

Run preflight, wait for its success line, then apply the update:

```powershell
.\upgrade-system.ps1 -Check
```

```powershell
.\upgrade-system.ps1
```

Native Windows execution and host ACL behavior remain target-environment checks.

Use the same completion and browser checks described above. For the saved remote installation, later starts use `.\start-remote.ps1`, and read-only status uses `.\start-remote.ps1 -Status`. A local-only installation uses the corresponding `start-fresh.ps1` commands.

If Windows blocks a downloaded script, review and unblock the trusted release through your normal Windows procedure. Do not lower the machine's execution policy globally to force this update through.

## If an update stops

Read the last error and, if present, the printed **Upgrade stopped during** phase and **Retained private backup directory**. Correct the specific problem while retaining the same installation, project and volumes.

| Where it stopped | What to do |
| --- | --- |
| Folder/version check or source copy | Correct the extracted folder or copy error. If the overlay was incomplete, repeat it from the complete v0.7.11 source, retaining `.env` and `storage`. Do not run the updater until the copy finishes. |
| Docker, database-volume or saved-profile checks | Open the existing Docker engine and confirm the original folder/profile. A missing volume must be located or recovered; do not create an empty replacement. A stopped tunnel should be started through the existing remote procedure before a new upgrade attempt, provided no earlier attempt reached migration. |
| Build or first read-only preflight | No migration or writer shutdown has occurred. Resolve the build/network problem or finish the reported café work, then repeat preflight. |
| Snapshot, dump or backup verification | Writers have been stopped, and migration has not started. Keep users out. Preserve the partial backup, correct permissions/free space/the reported mismatch, and rerun the complete updater. It creates a new backup directory. |
| Migration, café preparation or audit verification | Keep writers stopped and preserve the verified backup. Additive operations support reruns, but investigate the exact failure first. Rerun the updater against the same complete release; do not start the app alone or reseed it. |
| App/proxy restart | Migration may already be complete. The failure handler tries to stop writers again. Keep users out, inspect the reported Docker error and rerun the updater after correction. Do not restore only old PHP/JavaScript files over the updated database. |
| Terminal/Mac interruption | Open Docker and inspect the existing project. Do not assume the app is safe to start. Determine whether migration had begun and retain any `upgrade-backups` directory. Use the applicable phase above. |

The normal updater removes its lock when it exits. A forced process termination or power loss can leave an **empty** `storage/private/upgrade.lock` directory. Only after confirming no upgrade/helper process is still running, remove that empty directory, then retry the appropriate check:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
rmdir storage/private/upgrade.lock
```

PowerShell equivalent, after the same check:

```powershell
Remove-Item -LiteralPath 'storage/private/upgrade.lock'
```

If the directory is not empty or another upgrade is running, leave it in place and investigate. Do not use a recursive deletion command on private storage.

### If rollback is necessary

A rollback restores the **matching database dump, previous source and private configuration together**, with writers stopped. Restoring only the old source or only `.env` is not a rollback and can make the installation inconsistent. Retain the current database volume until a restore has been verified. The updater does not automatically restore, drop the database, or remove volumes.

Have the host administrator restore into an isolated target first, verify the saved epoch/keys and audit chain, and check the business records before planning the switch back. The exact restore command depends on the installed database credentials and backup location, so this guide does not provide an unverified destructive import into your live volume.

## Scope and validation

The automatic helper supports the original **`ec-ipoms-fresh-063`** bundled MySQL stack and its matching saved profiles. A custom project name, external database, separately managed production deployment, missing installation markers or inconsistent private keys needs its matching deployment procedure; do not edit markers/project names to force acceptance.

### Separately restricted database accounts

The current application needs no SMS database grants. The example privilege file excludes SMS writes. Existing grants, tables and records are not automatically revoked or dropped; a custom deployment should review its existing principals before changes. The bundled stack retains its existing database identity and private credentials.

Fresh verification and its limits are recorded in [v0.7.11 verification](docs/VERIFICATION_v0.7.11.md). Earlier QA folders are historical. Real email delivery, Docker startup, database backup/restore and external browser access must be checked on the intended host.
