# SMS verification and Business Owner setup — v0.7.5

**Business Owner is the administrator account in EC-IPOMS.** You can create an additional owner through an existing owner's account. The public **Set up Business Owner account** form is only for an installation that has never completed its first-owner setup.

The existing Mac installation remains at **`~/Documents/EC-IPOMS-v0.6.3`**, with Docker project **`ec-ipoms-fresh-063`** and its saved database and remote address. The old folder name does not mean its contents must remain at v0.6.3.

## Which owner process should I use?

| Situation | Correct process |
| --- | --- |
| An owner can already sign in to this café | That owner opens **Staff access → Owners → Invite owner**. |
| This installation has never had an owner and offers **Set up Business Owner account** | Complete the first-owner form with the mailbox selected by the installer. |
| An existing owner forgot their password | Use **Forgot password**, choosing an available verified recovery method. Creating a replacement first owner is not recovery. |
| The teacher needs to see the first-owner process again | Use the separate owner demo in section 6. Preserve the live café and its owners. |
| Someone should stop having owner access | Use **Change to employee** or **Deactivate account**, as described in section 5. |

SMS verifies control of a phone number. It does not prove legal business ownership, approve an employee's role, or grant administrator permissions. All Business Owners in this release are trusted co-administrators of the same café database.

## 1. Update the existing installation safely

Use the complete **v0.7.5** release ZIP. Extract it into `~/Downloads/EC-IPOMS-v0.7.5`, using the inner folder containing `VERSION`, `app`, `public`, `database`, `deploy`, and `upgrade-system.sh`. Keep that extracted release clean: do not run an installer or demo from it before using it as an update source.

Finish pending orders, kitchen work and dining sessions, release tables, close the business day, and ask staff to stop using the system. Open Docker Desktop on the hosting Mac.

Inspect the saved installation:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh start-remote.sh --status
```

If the saved remote installation is simply stopped and no previous upgrade was interrupted, start it with `sh start-remote.sh`. The updater requires the existing database and tunnel to be running. An installation that has never configured remote access uses its existing `start-fresh.sh` launcher instead; do not switch deployment profiles for this update.

The following block makes a private source/configuration backup and merges the new source into the existing folder. It refuses a release containing private installation files. It also refuses to overlay v0.7.5 over a later source release.

```sh
(
  set -eu
  ECIPOMS_EXISTING="$HOME/Documents/EC-IPOMS-v0.6.3"
  ECIPOMS_RELEASE="$HOME/Downloads/EC-IPOMS-v0.7.5"
  ECIPOMS_COPY="$HOME/Documents/EC-IPOMS-backups/before-v0.7.5-$(date -u '+%Y%m%dT%H%M%SZ')"

  test -d "$ECIPOMS_EXISTING/storage/private"
  test -f "$ECIPOMS_EXISTING/.env"
  test -f "$ECIPOMS_EXISTING/storage/private/fresh-install.complete"
  test -f "$ECIPOMS_RELEASE/upgrade-system.sh"
  test -f "$ECIPOMS_RELEASE/deploy/upgrade/host-files.php"
  test "$(cat "$ECIPOMS_RELEASE/VERSION")" = '0.7.5'
  case "$(cat "$ECIPOMS_EXISTING/VERSION")" in
    0.6.3|0.7.0|0.7.1|0.7.2|0.7.3|0.7.4|0.7.5) ;;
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
  test "$(cat "$ECIPOMS_EXISTING/VERSION")" = '0.7.5'
  printf '\nSource copied. Private previous-source backup: %s/source-before\n' "$ECIPOMS_COPY"
)
```

Stop if the block fails. Do not continue with a partial source copy. The source copy contains private settings and must be kept private. It is not a MySQL backup: the database lives in the existing Docker volume.

Prepare the optional SMS file in its disabled state, then run the updater:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-sms.sh
sh upgrade-system.sh --check
```

Continue only after the preflight reports that its read-only checks passed:

```sh
sh upgrade-system.sh
```

The updater validates the saved profiles and volume identities, stops application/mail/SMS writers, backs up the database and private configuration, applies the additive migrations, verifies the audit chain, and recreates the services. Save the printed private backup location under `storage/private/upgrade-backups/` and copy it, together with the matching previous-source backup, to protected off-device storage.

After a successful update, inspect the saved remote installation with `sh start-remote.sh --status`. The normal launcher remains `sh start-remote.sh`. `sh start-remote.sh --build` rebuilds and starts the saved stack when needed, including its SMS worker; it is not a substitute for the migration/update procedure.

If an upgrade stops after shutting down writers, preserve its backup and follow the reported recovery instructions before restarting. Do not run a fresh installer, regenerate keys, reseed the database, delete Docker volumes, use `docker compose down -v`, or copy an older release over a newer database. The updater deliberately stops on an unknown schema or mismatched installation. See the detailed [existing-installation update procedure](../UPDATING_v0.7.5.md) for the same backup/recovery mechanism; use the **v0.7.5** source and commands above for this update.

## 2. Configure real SMS delivery

### Provider requirements

The initial adapter uses **Semaphore** for Philippine mobile numbers. The business needs its own Semaphore account, sufficient SMS credits, API key, and an approved sender name. Register a suitable name such as `Eclissi`; entering it in EC-IPOMS does not register or approve it with the provider. An approved sender must contain 1–11 alphanumeric characters for this adapter.

Semaphore documents a dedicated OTP route costing two credits per single SMS segment. Its public pricing pages disagree about whether the quoted ₱0.56 credit includes VAT. Its FAQ estimates sender approval at up to five business days, while a November 2026 provider article estimates one to two business weeks and lists business registration, BIR and authorization documents. Confirm current charges and onboarding requirements in the business's provider account before purchasing or relying on a launch date. Primary references: [API](https://semaphore.co/docs), [pricing](https://semaphore.co/), [FAQ](https://semaphore.co/faq), and [sender registration guidance](https://blog.semaphore.co/2026/11/23/sending-sms-links-philippines/).

### Private configuration location

On the hosting Mac, the new provider file is:

```text
~/Documents/EC-IPOMS-v0.6.3/storage/private/sms/provider.env
```

It is separate from `.env`, `storage/private/lan-app.env`, `storage/private/remote-app.env`, and the SMTP worker profile. **Do not add SMS keys to those existing files.** The saved remote/LAN profiles are checked for consistency; replacing their keys or casually editing them can break startup and access to existing records.

Create the disabled file if necessary and edit it locally:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
sh setup-sms.sh
nano storage/private/sms/provider.env
```

`setup-sms.sh` creates a private directory and file with modes 700 and 600. It preserves an existing file and does not contact Semaphore. Set these three fields using your own approved provider details:

```dotenv
SMS_PROVIDER=semaphore
SMS_SEMAPHORE_API_KEY=YOUR_ACTUAL_API_KEY
SMS_SENDER_NAME=YOUR_APPROVED_SENDER
```

The capitalized values are placeholders. Replace them locally; do not send the API key in chat, commit it to the project, put it into a source ZIP, or pass it as a command-line argument. The SMS file accepts only these three settings. If the provider account is not ready, leave `SMS_PROVIDER=disabled`; do not enable it with invented credentials. A missing optional profile leaves SMS unavailable; an invalid enabled profile fails closed.

For an existing Windows host, the equivalent private-file preparation is:

```powershell
Set-Location -LiteralPath (Join-Path ([Environment]::GetFolderPath('MyDocuments')) 'EC-IPOMS-v0.6.3')
.\setup-sms.ps1
notepad .\storage\private\sms\provider.env
```

The PowerShell helper preserves existing settings and protects the SMS directory with a private Windows ACL. Its Windows behavior still needs acceptance testing on the intended host. Do not run either helper from the untouched release folder you plan to use for a live source update: it creates a private `storage` directory there.

### Reload and check the saved remote stack

After editing, recreate the application and SMS worker so both use the same current settings:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.6.3"
docker compose -p ec-ipoms-fresh-063 \
  --env-file storage/private/remote-compose.env \
  -f compose.remote.yaml \
  up -d --no-deps --force-recreate app sms-worker

docker compose -p ec-ipoms-fresh-063 \
  --env-file storage/private/remote-compose.env \
  -f compose.remote.yaml \
  exec sms-worker php bin/console.php sms-check
```

Use these commands only for the already configured remote installation. For the original fresh/LAN stack, use its saved `storage/private/lan-compose.env` and `compose.fresh.yaml` instead. A separately managed `compose.lan.yaml` deployment must keep its own existing project/profile.

In PowerShell, run the same Docker commands as single lines:

```powershell
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/remote-compose.env -f compose.remote.yaml up -d --no-deps --force-recreate app sms-worker
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/remote-compose.env -f compose.remote.yaml exec sms-worker php bin/console.php sms-check
```

The SMS directory must exist before startup; these Compose mounts deliberately refuse to create it automatically. The fresh installer creates that directory, and `setup-sms` prepares it for an existing installation. Both app and SMS worker use the same dedicated provider file while retaining their saved application profile and origin. Editing the provider file alone does not reload the Apache copy; recreate both services as shown above.

`sms-check` reads local settings and queue information. **It does not send a text, authenticate with Semaphore, or prove handset delivery.** The dedicated worker checks for queued requests every two seconds; it sends only when an application action has queued a request. Starting an enabled worker can therefore deliver already queued requests and consume provider credits.

For a separately managed native PHP deployment, the explicit equivalents are:

```sh
php bin/console.php sms-check \
  --config=/absolute/path/to/existing-app.env \
  --sms-config=/absolute/path/to/private/provider.env

php bin/console.php sms-worker \
  --config=/absolute/path/to/existing-app.env \
  --sms-config=/absolute/path/to/private/provider.env \
  --limit=10
```

Those paths must be the deployment's real private files, not literal example paths. The second command **delivers queued requests**; do not use it as a harmless configuration check. The Docker worker already runs this loop, so a second manual worker is normally unnecessary.

## 3. Registration, recovery and phone changes

When SMS is enabled, new registrations first prove the Philippine mobile number using the six-digit code sent to that phone. The code lasts five minutes and is single use. There are five incorrect-code attempts within the verification limit; resending does not reset that budget. The interface offers resend after one minute, but additional account, phone, network and installation limits can delay another send. Wait instead of repeatedly submitting requests.

Registration still uses the email link to establish control of the account's email address and choose the password. **Copy that link into the same browser profile and session used for mobile verification.** Keep any private/incognito session open. An email app's built-in browser, another browser profile or a cleared session does not carry the original verification. If you changed sessions, restart registration there and verify your own number again. This requirement continues to apply to an already SMS-backed signup if SMS is subsequently disabled. An employee then waits for an owner to approve the role. Verifying a phone number or email does not immediately grant access to café operations.

A normal public response or countdown is **not confirmation that a text was queued or delivered**. Ineligible and rate-limited requests deliberately receive a neutral response, and public code errors do not disclose the private attempt budget or whether a recovery account exists. The browser's expiry timer describes the requested verification window; it does not show provider or handset status. Use the latest text that actually arrives, and use email recovery when available if SMS cannot complete.

**Forgot password** keeps email recovery and adds SMS recovery for accounts that already have a verified phone number. Enter the account's username or email; the application chooses its saved verified recovery number. It does not send recovery codes to an arbitrary number entered at sign-in. A phone typed into the ordinary contact field in an older release is not automatically trusted for recovery. Add and verify a recovery phone while you can still sign in, and finish SMS verification and password creation in the same browser session.

To add or change a recovery phone, open **My account → Recovery mobile number**, supply the current password, and prove the new number. The change revokes existing sessions and triggers a security notice. Emergency and family contact numbers are separate profile information and are not recovery destinations.

After a successful password reset, sign in normally with the new password. If you have lost the phone or a code does not arrive, use the existing email recovery option. Do not ask an employee to attach a new unverified number to an account as a shortcut.

The provider's accepted/queued status does not prove receipt. A network timeout can occur after a message was accepted, so the system does not blindly replay a failed provider request. If that text eventually arrives, the code remains subject to its original deadline and verification rules. Codes, API credentials and full provider response bodies are excluded from public errors.

SMS can be intercepted or transferred through SIM-swap and number-porting attacks. It is not phishing-resistant, and registration verification alone is not MFA at every sign-in. The [NIST authentication guidance](https://pages.nist.gov/800-63-4/sp800-63b.html) and [OWASP recovery guidance](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html) support short-lived, single-use, throttled recovery and verified recovery destinations. Keep owner credentials and the host/provider accounts protected.

## 4. Create the first actual Business Owner

On the **existing café**, first check whether an owner already exists. If one does, go to section 5. Updating the source does not erase the owner, change their password, or reopen first-owner registration.

For a genuinely unclaimed installation:

1. Open its correct saved address. The homepage offers **Set up Business Owner account** only when bootstrap remains unsealed, no owner exists, and the installer selected an owner mailbox.
2. Enter the intended owner's full name, username and exactly that selected email address. If SMS is enabled, verify the owner's phone as requested before submitting registration.
3. Open the email link within its five-minute lifetime. If you verified a phone, paste the link into that same browser profile and session. Complete the password form using the displayed requirements.
4. Sign in with the new username and password. First-owner setup is now sealed.

The initial mailbox is chosen locally during installation, using `setup-fresh.sh --owner-email=...` or the isolated demo's `--owner-email` option. `configure-owner` is an installer command that only selects the mailbox on an unclaimed database; it does not create an account or send an email. It refuses an already owned/sealed database. It is not an existing-owner recovery or replacement command.

If the first-owner button is absent, do not edit the database's bootstrap state, remove staff records, regenerate `.env`, or alter a hashed remote profile. Confirm whether this is the existing installation, whether an owner already exists, and whether the original installer selected the correct mailbox. A missing or incorrect initial mailbox in a saved Docker installation needs a review of that installation's matching profiles; changing one copy alone is unsafe.

SMTP must be configured for inbox links to arrive. The original fresh installer uses private local mail files until SMTP is configured; an SMS provider does not configure email. The [owner demo guide](OWNER_DEMO_v0.7.3.md) explains the separate SMTP settings and the difference between a locally accepted queue request and actual inbox delivery.

## 5. Add, remove or deactivate owners

### Add another owner to this café

1. Sign in with an active Business Owner account using its full username/password sign-in.
2. Open **Staff access → Owners → Invite owner**.
3. Enter the recipient's own email address and a short reason. Read the full-access acknowledgement and submit. Confirm your current password if the application asks; review the retained form and submit again if required.
4. The recipient opens the invitation email within five minutes and completes acceptance.

| Recipient | Acceptance requirements |
| --- | --- |
| New person/email | Full name, available username, password and confirmation; a verified phone proof is also required when SMS is enabled. |
| Existing active, verified employee | Their current account password and the authorized email link. Their existing identity and history are retained; this promotion does not require them to create a new account. |
| Inactive, pending, quarantined, unfinished or already-owner account | Cannot use a new owner invitation as a shortcut around its current status. Review the account first. |

New invitation recipients who need SMS complete phone verification and the invitation form in the same browser session while the invitation remains valid. If the link expires, ask an active owner for a new invitation. An employee cannot become an owner by selecting an employee role during signup or through ordinary employee role editing.

**Resend / Invite again** issues a new invitation and invalidates the previous pending link. **Revoke invitation** closes a still-pending invitation. Invitations also become invalid if the authorizing owner's access changes or the invited existing account no longer matches the bound account state. Sending a link does not itself create or promote an owner.

### Remove access without destroying transaction history

Open the person's row in **Staff access → Owners**:

| Action | Result |
| --- | --- |
| **Change to employee** | Removes owner permissions. Choose Lead Operator, Cashier, Kitchen Staff, Inventory Staff or Inventory Viewer. The existing account's active/inactive status is retained. |
| **Deactivate account** | Prevents sign-in and revokes sessions. The account and historical owner designation remain recorded. |
| **Revoke invitation** | Prevents an unaccepted invitation from granting ownership. It does not remove an already accepted owner. |

Provide a reason and confirm your current password when requested. The password confirmation must be recent; the server uses a five-minute freshness window. A stale account version is rejected so a form cannot silently overwrite a newer access decision.

**Another usable, active, verified owner must remain.** A disabled, unverified, quarantined or incomplete account does not satisfy that safeguard. You can demote or deactivate your own account only when another usable owner remains, and doing so signs you out. First create and verify the replacement owner's access before the outgoing owner steps down.

There is no physical **Delete owner** operation. Orders, payments, inventory activity and audit events retain their original staff IDs. Access changes and their reasons are available in the owner-visible **Staff activity** report. This is how the system removes access while preserving accountability.

An inactive owner can be changed to an employee while remaining inactive. Reactivation is then a separate employee-management decision. If they should later regain ownership, an active owner must send a fresh invitation for them to accept. Do not use an old expired link or a database edit.

All current owners have equivalent administrative authority. The last-owner check prevents removing the last usable administrator; it is not a second owner's approval of every change. This release does not claim independent two-person approval or mandatory phishing-resistant MFA for ownership changes. More detail: [Business Owner account rules](OWNER_ACCOUNTS_v0.7.3.md).

## 6. Show first-owner creation to the teacher

The dedicated owner demo uses a separate working folder, Docker project, database, keys and localhost address. It preserves the live café. Its standard setup demonstrates the email-based first-owner ceremony and does not inherit the live café's SMS credentials or worker.

Make a new demo copy from the untouched extracted release, not from the live installation:

```sh
(
  set -eu
  ECIPOMS_DEMO_SOURCE="$HOME/Downloads/EC-IPOMS-v0.7.5"
  ECIPOMS_DEMO_COPY="$HOME/Documents/EC-IPOMS-owner-demo-v0.7.5"
  test -f "$ECIPOMS_DEMO_SOURCE/setup-owner-demo.sh"
  test "$(cat "$ECIPOMS_DEMO_SOURCE/VERSION")" = '0.7.5'
  for ECIPOMS_PRIVATE_PATH in .env storage vendor .git; do
    test ! -e "$ECIPOMS_DEMO_SOURCE/$ECIPOMS_PRIVATE_PATH"
    test ! -L "$ECIPOMS_DEMO_SOURCE/$ECIPOMS_PRIVATE_PATH"
  done
  test ! -e "$ECIPOMS_DEMO_COPY"
  test ! -L "$ECIPOMS_DEMO_COPY"
  umask 077
  mkdir -m 700 "$ECIPOMS_DEMO_COPY"
  ditto "$ECIPOMS_DEMO_SOURCE" "$ECIPOMS_DEMO_COPY"
)
```

If the café's private worker file already contains working SMTP settings, the demo can import only those sender settings. Replace `YOUR_REAL_OWNER_EMAIL` with the actual recipient before running:

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.5"
sh setup-owner-demo.sh \
  --owner-email "YOUR_REAL_OWNER_EMAIL" \
  --smtp-from "$HOME/Documents/EC-IPOMS-v0.6.3/storage/private/worker.env"
```

If that worker still uses a local file sink, follow the separate private SMTP-file procedure in the [owner demo guide](OWNER_DEMO_v0.7.3.md#2-select-the-real-owner-mailbox-and-smtp-sender). Do not put an SMTP password in a command argument.

Open **http://localhost:8092** in a dedicated private browser session on this Mac. Choose **Set up Business Owner account**, submit the selected owner's details, copy the emailed link into the same private session, and finish the password form before expiry. Opening `localhost` on a phone points to the phone, not this Mac. Keep the live café in a different browser session.

The demo creates no default administrator password. Setup does not create the owner; the recipient completes the real application flow. Its worker sends email only when the application queues a request.

Use these commands individually as needed:

```sh
sh start-owner-demo.sh --status
sh start-owner-demo.sh --mail-status
sh stop-owner-demo.sh
sh start-owner-demo.sh
```

Stopping preserves the demo's accounts and volumes. To show first-owner creation again, stop that demo and start a **new named run**, rather than deleting its owner:

```sh
sh setup-owner-demo.sh \
  --name lesson2 \
  --port 8092 \
  --owner-email "YOUR_REAL_OWNER_EMAIL" \
  --smtp-from "$HOME/Documents/EC-IPOMS-v0.6.3/storage/private/worker.env"
```

Use `--name lesson2` with subsequent start/stop/status commands. If the earlier demo remains running, use another free port, such as 8093, and a different browser profile. Never merge a used demo folder back into the live café.

## What setup checks do and do not establish

The documented commands reflect the actual launchers and CLI interfaces in this release. Local configuration checks and offline transport tests do not prove a provider account is approved, that a real phone receives a text, that an email reaches an inbox, or that the saved public URL is reachable from another network.

Before relying on delivery, the business should use its configured account and intended recipient to perform a deliberate application verification and confirm receipt, expiry and subsequent sign-in. This guide does not itself send a message, create an owner, remove a live account or purchase credits.

See [v0.7.5 verification](VERIFICATION_v0.7.5.md) for the release checks actually executed and their limits. The versioned v0.7.3 owner/demo documents remain useful for their existing workflows; the SMS requirements in this guide apply when SMS is enabled in v0.7.5.
