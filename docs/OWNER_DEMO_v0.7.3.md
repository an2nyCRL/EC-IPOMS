# First-owner classroom demo — v0.7.3

These instructions apply to the packaged **v0.7.6** source. The filename and historical verification references are retained. Use a separate demo working copy; do not delete or reset the live café's owner account to repeat first-owner setup.

This starts a separate, empty EC-IPOMS installation so the teacher can see the real **Set up Business Owner → email link → choose password → sign in** flow. The existing café folder, its owners and the `ec-ipoms-fresh-063` database remain in place.

The default demo address is **http://localhost:8092**. Run it on the Mac that will display the demonstration. Open the email link on that same Mac, in the dedicated browser session used for the demo. This address is not a remote, LAN or Tailscale address.

## 1. Make a separate demo working copy

Keep the freshly extracted `~/Downloads/EC-IPOMS-v0.7.6` release clean for the live update instructions. A running demo creates `storage/` with private keys and configuration, so **do not use a previously run demo folder as the source for a live update**.

The following Mac command refuses an existing destination and refuses a source containing installation state. It copies application files to a new demo folder; it does not copy the existing café installation.

```sh
(
  set -eu
  DEMO_RELEASE="$HOME/Downloads/EC-IPOMS-v0.7.6"
  DEMO_WORKING_COPY="$HOME/Documents/EC-IPOMS-owner-demo-v0.7.6"
  if [ ! -f "$DEMO_RELEASE/setup-owner-demo.sh" ]; then
    printf '%s\n' 'Extract the complete v0.7.6 release into Downloads first.' >&2
    exit 1
  fi
  if [ -e "$DEMO_RELEASE/storage" ] || [ -L "$DEMO_RELEASE/storage" ] || [ -e "$DEMO_RELEASE/.env" ] || [ -L "$DEMO_RELEASE/.env" ]; then
    printf '%s\n' 'Use a clean extracted release, not a previously configured installation.' >&2
    exit 1
  fi
  if [ -e "$DEMO_WORKING_COPY" ] || [ -L "$DEMO_WORKING_COPY" ]; then
    printf '%s\n' 'The demo working folder already exists. Preserve it; use its start command or choose a different new folder name.' >&2
    exit 1
  fi
  mkdir "$DEMO_WORKING_COPY"
  ditto "$DEMO_RELEASE" "$DEMO_WORKING_COPY"
)
```

Leave `~/Documents/EC-IPOMS-v0.6.3` where it is. The commands below run from the new `EC-IPOMS-owner-demo-v0.7.6` copy.

## 2. Select the real owner mailbox and SMTP sender

Start Docker Desktop on this Mac. The first build needs internet access to download its PHP/MySQL images and locked Composer dependencies. Host PHP and Composer are not required by the launchers.

The owner email is the real mailbox that will complete first-owner registration. It can differ from the sender mailbox. Only the explicitly selected owner address can claim this installation; supplying it to setup does not create an account or send a registration email.

### If the existing café already sends SMTP email

The existing fresh-install worker configuration is at:

```text
~/Documents/EC-IPOMS-v0.6.3/storage/private/worker.env
```

Use it only if it already contains working `MAIL_TRANSPORT=smtp` sender settings. The demo reads that file without modifying it and imports only `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM` and `MAIL_FROM_NAME`. It generates its own database credentials, application keys, outbox keys and deployment epoch. If an older worker uses `SMTP_KEY`, put that sender password into `MAIL_PASSWORD` in the separate demo sender file described below; the legacy key is not imported.

Replace `YOUR_REAL_OWNER_EMAIL` before running:

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.6"
sh setup-owner-demo.sh \
  --owner-email "YOUR_REAL_OWNER_EMAIL" \
  --smtp-from "$HOME/Documents/EC-IPOMS-v0.6.3/storage/private/worker.env"
```

Both `--option value` and `--option=value` are supported. No SMTP password belongs in a command argument.

### If the existing worker uses a local file sink or has no SMTP settings

Create a private sender file in the new demo copy. `cp -n` keeps an existing sender file intact.

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.6"
umask 077
mkdir -p storage/owner-demo-smtp
cp -n deploy/owner-demo/smtp.example.env storage/owner-demo-smtp/sender.env
chmod 600 storage/owner-demo-smtp/sender.env
nano storage/owner-demo-smtp/sender.env
```

Replace the template values with the sender provider's SMTP settings. The worker supports **587/starttls** or **465/smtps**. For Gmail, use the complete sender address for both `MAIL_USERNAME` and `MAIL_FROM`, and its 16-character Google App Password. The ordinary Gmail password does not satisfy this configuration. Google requires 2-Step Verification for app passwords, and some managed or protected accounts cannot use them; see [Google’s app-password guidance](https://support.google.com/accounts/answer/185833).

Then run:

```sh
sh setup-owner-demo.sh \
  --owner-email "YOUR_REAL_OWNER_EMAIL" \
  --smtp-from "$PWD/storage/owner-demo-smtp/sender.env"
```

The launcher requires real SMTP configuration. It does not silently use a file sink. Setup performs local mail configuration/key/epoch checks; those checks **do not establish an SMTP connection or prove inbox delivery**. The worker begins processing when the application queues an actual registration request.

## 3. Demonstrate the real first-owner flow

1. Open **http://localhost:8092** in a dedicated private browser session on this Mac. Keep the regular café session in its existing browser session.
2. Choose **Set up Business Owner**. Enter the owner's name, a username and exactly the owner email selected during setup.
3. Submit the form. No owner account exists yet. The normal application queues the registration email, and the demo worker checks the queue every 10 seconds.
4. Read the email on this Mac. **Copy its link into the same dedicated private browser window** if the mail app would otherwise open a different browser session. Complete the password form within the five-minute limit shown by the application; opening the link does not extend its expiry.
5. Choose and confirm the password, using the requirements displayed on the page. Complete the form, then sign in with the new username and password.

Owner setup closes once that owner is created. The demo starts with the supplied café catalog and initial tables, but with **zero staff accounts, zero opening inventory stock and zero orders**. No default administrator, demo-owner password, confirmation-code shortcut or bypass account is created.

If a phone or another computer opens the link, `localhost` means that other device, so it will not reach this Mac. Copy the link back to the demo browser on the hosting Mac. When running more than one localhost installation at once, use separate browser profiles for them; cookies are not separated by port numbers, as described in [RFC 6265, section 8.5](https://datatracker.ietf.org/doc/html/rfc6265#section-8.5).

## 4. Stop, resume or check this demo

Run these from the demo working copy:

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.6"
sh stop-owner-demo.sh
sh start-owner-demo.sh
sh start-owner-demo.sh --status
sh start-owner-demo.sh --mail-status
```

Run the commands individually as needed. **Stop** stops only this demo's application, worker and database containers and keeps its accounts, keys and volumes. **Start** resumes the same installation. It refuses a missing database volume rather than creating an empty replacement. **Status** reads container status; **mail status** reads queue counts and does not send email. Start the demo before requesting mail status.

If an email does not arrive, check the recipient, spam folder and mail queue status. A transport-accepted count means the SMTP provider accepted the message; it does not prove inbox delivery. Correct sender settings in this demo's `storage/owner-demo/default/worker.env`, then stop and start this demo and request a new link through the form. Only the `MAIL_*` sender fields listed above may be changed; changing its database or identity settings makes startup refuse the profile. Sender changes in the existing café's worker file are not automatically synchronized to a demo that already exists.

If setup failed after reserving a profile, preserve that profile and use a new run name after fixing the cause. A partial demo with a generated profile can be stopped with its normal stop command. An uninitialized profile cannot start the application. Do not rerun `setup-fresh.sh`, generate replacement live keys, or delete an existing owner to retry the demonstration.

## 5. Repeat owner creation with a new isolated run

Re-running setup with the same name is deliberately refused, including after the owner has been created. To present first-owner creation again, stop the previous demo and choose a new name:

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.6"
sh stop-owner-demo.sh
sh setup-owner-demo.sh \
  --name lesson2 \
  --port 8092 \
  --owner-email "YOUR_REAL_OWNER_EMAIL" \
  --smtp-from "$HOME/Documents/EC-IPOMS-v0.6.3/storage/private/worker.env"
```

Use the private sender file from section 2 instead if that is where SMTP is configured. `lesson2` gets a new empty database, keys and epoch; the previous demo remains preserved. The same real owner mailbox can be used for the new independent installation. Close the previous private browser session before beginning this run.

For subsequent commands, keep its name:

```sh
sh start-owner-demo.sh --name lesson2
sh start-owner-demo.sh --name lesson2 --mail-status
sh stop-owner-demo.sh --name lesson2
```

If the previous demo should stay running, use another unused port such as `--port 8093` for the new run and a separate browser profile. Setup refuses a port already used by a container or a detected local listener; it does not stop another installation to free the port.

Run names use 1–24 lowercase letters, digits or hyphens, start with a letter and end with a letter or digit. Names select a fixed demo prefix and a fixed subdirectory; they cannot select an arbitrary Compose project or filesystem destination.

## What is isolated

| Resource | Default run | `--name lesson2` |
|---|---|---|
| Docker project | `ec-ipoms-owner-demo` | `ec-ipoms-owner-demo-lesson2` |
| Private profile within the demo copy | `storage/owner-demo/default/` | `storage/owner-demo/lesson2/` |
| Database volume | `ec-ipoms-owner-demo-db` | `ec-ipoms-owner-demo-lesson2-db` |
| Runtime/session volume | `ec-ipoms-owner-demo-runtime` | `ec-ipoms-owner-demo-lesson2-runtime` |
| Mail volume | `ec-ipoms-owner-demo-mail` | `ec-ipoms-owner-demo-lesson2-mail` |
| Network | `ec-ipoms-owner-demo-network` | `ec-ipoms-owner-demo-lesson2-network` |
| Local image | `ec-ipoms-owner-demo:local` | `ec-ipoms-owner-demo-lesson2:local` |

Each MySQL container contains its own `ec_ipoms_owner_demo` database; identical internal database names do not share storage or a network. The database has no published host port. Only the app is published, bound to `127.0.0.1`. The mail volume is separate even though SMTP delivery does not create local inbox files.

The application receives only its generated application profile. The worker receives only its generated worker profile. The private files are created with mode `0600` inside a new `0700` profile directory. The demo image uses explicit source copies and a [Dockerfile-specific build-context allowlist](https://docs.docker.com/build/concepts/context/#dockerignore-files); existing `.env`, worker credentials, storage and databases are excluded. The source SMTP file is mounted read-only into a network-disabled, one-off generator, never copied into the image.

The demo runs in development/demo billing mode. It does not configure HTTPS, a remote proxy, Tailscale, public access or the existing café. The supplied scripts contain no database-clone, owner-delete, volume-delete or reset operation. All retained runs occupy disk space until separately reviewed and managed locally.

## Validation included with this release

| Check | Result | Scope |
|---|---|---|
| `tests/owner-demo-profile-v073.php` | 8 passed | Native PHP, fresh migrations and café preparation, generated key/config isolation, mailbox restriction, five-minute owner-link completion, repeat refusal. |
| `tests/owner-demo-launchers-v073.py` | 11 passed | Real shell launchers against mocked Docker, native profile generation, existing-file/resource preservation, named runs, missing DB protection, collisions, inherited Compose overrides, interrupted setup, quoted argument handling and static Compose/build isolation checks. |

Results are recorded in the matching `*-results.json` files. The PHP service test uses an isolated temporary SQLite database and a **test-only** private file sink so no real email is sent. The released launcher still requires SMTP.

No Docker daemon, real container build, MySQL container, SMTP provider, inbox delivery, Mac device or rendered browser was available for these checks. Perform the actual homepage/email-link demonstration on the hosting Mac before the presentation; these automated checks do not claim that device or delivery verification has already happened.
