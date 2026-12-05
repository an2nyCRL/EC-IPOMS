# First-owner classroom demo — v0.7.11

Use this guide with the **v0.7.11** release. It creates a separate demonstration installation for the teacher to register the first owner. Your existing café installation and owner accounts stay in place. For adding or removing owners in the existing café, use [Business Owner accounts](OWNER_ACCOUNTS_v0.7.11.md).

This starts a separate, empty EC-IPOMS installation so the teacher can see the real **Set up Business Owner account → email link → choose password → sign in** flow. The existing café folder, its owners and the `ec-ipoms-fresh-063` database remain in place.

The default demo address is **http://localhost:8092**. Run it on the Mac that will display the demonstration. Open the email link on that same Mac, in the dedicated browser session used for the demo. This address is not a remote, LAN or Tailscale address.

## 1. Make a separate demo working copy

Keep the freshly extracted `~/Downloads/EC-IPOMS-v0.7.11` release clean for the live update instructions. A running demo creates `storage/` with private keys and configuration, so **do not use a previously run demo folder as the source for a live update**.

The following Mac command refuses an existing destination and refuses a source containing installation state. It copies application files to a new demo folder; it does not copy the existing café installation.

```sh
(
  set -eu
  DEMO_RELEASE="$HOME/Downloads/EC-IPOMS-v0.7.11"
  DEMO_WORKING_COPY="$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
  if [ ! -f "$DEMO_RELEASE/setup-owner-demo.sh" ]; then
    printf '%s\n' 'Extract the complete v0.7.11 release into Downloads first.' >&2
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

Leave `~/Documents/EC-IPOMS-v0.6.3` where it is. The commands below run from the new `EC-IPOMS-owner-demo-v0.7.11` copy.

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
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
sh setup-owner-demo.sh \
  --owner-email "YOUR_REAL_OWNER_EMAIL" \
  --smtp-from "$HOME/Documents/EC-IPOMS-v0.6.3/storage/private/worker.env"
```

Both `--option value` and `--option=value` are supported. No SMTP password belongs in a command argument.

### If the existing worker uses a local file sink or has no SMTP settings

Create a private sender file in the new demo copy. `cp -n` keeps an existing sender file intact.

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
umask 077
mkdir -p storage/owner-demo-smtp
cp -n deploy/owner-demo/smtp.example.env storage/owner-demo-smtp/sender.env
chmod 600 storage/owner-demo-smtp/sender.env
nano storage/owner-demo-smtp/sender.env
```

Replace the template values with the sender provider's SMTP settings. The worker supports **587/starttls** or **465/smtps**. Use the credentials that your mail provider requires for an application sender. Keep this private sender file on the hosting Mac; it must not be committed to the repository. The receiving owner mailbox can be different from the sending mailbox.

Then run:

```sh
sh setup-owner-demo.sh \
  --owner-email "YOUR_REAL_OWNER_EMAIL" \
  --smtp-from "$PWD/storage/owner-demo-smtp/sender.env"
```

The launcher requires real SMTP configuration. It does not silently use a file sink. Setup performs local mail configuration/key/epoch checks; those checks **do not establish an SMTP connection or prove inbox delivery**. The worker begins processing when the application queues an actual registration request.

## 3. Demonstrate the real first-owner flow

1. Open **http://localhost:8092** in a dedicated private browser session on this Mac. Keep the regular café session in its existing browser session.
2. Choose **Set up Business Owner account**. Enter the owner's name, a username and exactly the owner email selected during setup.
3. Submit the form. No owner account exists yet. The normal application queues the registration email, and the demo worker checks the queue every 10 seconds.
4. Read the email on this Mac. **Copy its link into the same dedicated private browser window** if the mail app would otherwise open a different browser session. Complete the password form within the five-minute limit shown by the application; opening the link does not extend its expiry.
5. Choose and confirm a password of **6–15 characters**, using the requirements displayed on the page. Complete the form, then sign in with the new username and password.

Owner setup closes once that owner is created. Before registration, the demo has the supplied café catalog and initial tables, with **zero staff accounts, zero opening inventory stock and zero orders**. After the first owner successfully signs in, v0.7.11 automatically prepares the fictional classroom inventory. Open **Inventory → Stock** and search **Sample**; no separate load command or username argument is required. This first-owner setup creates no shared role account and supplies no default administrator password. The teacher chooses the first owner's password through the genuine email flow.

The samples belong to this demo café and are visible to all inventory-authorized accounts. Later sign-ins and restarts preserve used quantities, edited dates and purchase progress. If preparation fails, owner sign-in still works and a notice is shown; sign out/sign in again to retry, and ask the host maintainer to review a persistent setup issue. Production or non-demo configurations do not receive these sample records.

If a phone or another computer opens the link, `localhost` means that other device, so it will not reach this Mac. Copy the link back to the demo browser on the hosting Mac. When running more than one localhost installation at once, use separate browser profiles for them so that their sign-in sessions do not interfere. Port 8092 identifies this demo; it does not create a separate cookie identity.

## Prepare the six teacher roles after first-owner registration

Once the genuine first owner exists, the host can add all six published classroom-role accounts to this selected demo:

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
sh setup-teacher-accounts.sh --owner-demo
```

For a named run, use `sh setup-teacher-accounts.sh --owner-demo --name lesson2`. The six usernames/passwords are in [Teacher accounts](TEACHER_ACCOUNTS_v0.7.11.md). They use this demo's local address; they do not appear in the existing café unless the host also prepares them there.

This is an explicit second step. It requires a usable existing owner, preserves that owner's account/password and does not claim the first owner or reopen setup. The synthetic role fixtures are preapproved so operational tests can start immediately. They cannot receive real email; continue using a real-mailbox account for registration, invitation and password-reset tests. Repeating the teacher setup preserves changed passwords, roles, status and history.

After the role evaluation, use `sh setup-teacher-accounts.sh --owner-demo --disable`, adding `--name lesson2` for that named run. It deactivates only the six prepared teacher accounts and revokes their access. A usable owner outside the teacher set must remain; their recorded actions remain in history.

## 4. Stop, resume or check this demo

Run these from the demo working copy:

```sh
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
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
cd "$HOME/Documents/EC-IPOMS-owner-demo-v0.7.11"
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

The application receives only its generated application profile. The worker receives only its generated worker profile. The private files are created with mode `0600` inside a new `0700` profile directory. The demo image uses explicit source copies and its [Dockerfile-specific build-context allowlist](../deploy/owner-demo/Dockerfile.dockerignore); existing `.env`, worker credentials, storage and databases are excluded. The source SMTP file is mounted read-only into a network-disabled, one-off generator, never copied into the image.

The demo runs in development/demo billing mode. It does not configure HTTPS, a remote proxy, Tailscale, public access or the existing café. The supplied scripts contain no database-clone, owner-delete, volume-delete or reset operation. All retained runs occupy disk space until separately reviewed and managed locally.

## Before the classroom presentation

Complete one real run on the hosting Mac before the teacher's demonstration:

1. Confirm that Docker Desktop starts the demo and the homepage opens at the address printed by setup.
2. Request the owner's verification email and confirm that it reaches the intended mailbox.
3. Open the latest link on the hosting Mac and submit the password form within five minutes of issuance.
4. Sign in as the new owner and open **Staff access → Owners**. Confirm that the account is shown and that the last-owner safeguard is explained.
5. Open **Inventory → Stock**, search **Sample** and confirm the automatically prepared classroom inventory appears after owner sign-in. Check the same records with another approved inventory-authorized account, or prepare the teacher fixtures and compare `teacherstock` with `teacherviewer`.
6. If the teacher needs to repeat first-owner registration, stop that run and create a new named run as described above.

The source includes `tests/owner-demo-profile-v073.php` and `tests/owner-demo-launchers-v073.py`. Their historical filenames remain because the underlying owner-demo behavior is preserved. They cover isolated profile creation, mailbox restrictions, link completion, repeat refusal, named runs, preservation checks and launcher behavior using test adapters.

Those automated tests do not establish that Docker Desktop, the actual MySQL container, SMTP credentials, the inbox or the classroom Mac work together. Automated interface checks also do not send real email or change an existing owner's account. The steps above are the device, delivery and sample-availability checks for your presentation.
