# EC-IPOMS v0.7.6 — fresh Docker setup

For an existing v0.6.3–v0.7.5 installation, use [UPDATING_v0.7.6.md](UPDATING_v0.7.6.md) instead of these fresh-install steps. Keep its original database and private configuration.

For a classroom owner-registration demonstration alongside an existing café, use [the isolated owner demo](docs/OWNER_DEMO_v0.7.3.md).

This guide is for an empty installation using `EC-IPOMS_v0.7.6_Complete.zip`. It uses the stable Docker project name **ec-ipoms-fresh-063**; if that project already exists, return to its existing folder and update it. A fresh installation has the 91-item supplied menu, zero-stock definitions, empty sales history and no default application accounts. The first owner must verify the explicitly configured mailbox and choose their own password.

## 1. Choose the host

One laptop hosts the shared system. Docker runs the application, MySQL database, automatic email worker, HTTPS proxy and Tailscale tunnel on that laptop. Your phone and classmates' Windows laptops open the resulting HTTPS address in their browsers. They do not install Docker or Tailscale just to use this shared system.

The host laptop must be awake, connected to the internet, and running Docker. A browser cannot turn on a powered-off laptop. For a presentation, keep the host connected to power and prevent sleep while presenting. Closing the browser or VS Code does not itself stop the containers.

The public address comes from Tailscale Funnel. It is an HTTPS website address, not a Docker-internal IP. Funnel is reachable outside your Wi-Fi, including from mobile data. The EC-IPOMS sign-in page remains the application access boundary. Keep account passwords private.

## 2. Prepare Docker and the folder

### Mac host

1. If Docker Desktop already works, keep that installation. Otherwise install [Docker Desktop for Mac](https://docs.docker.com/desktop/setup/install/mac-install/). Choose Apple silicon for an M-series Mac, or Intel for an Intel Mac. Open Docker Desktop and wait until its engine is running.
2. In Docker Desktop's Containers view, stop the old EC-IPOMS project if it is running. Leave its containers and volumes in place. The old system is separate from this fresh installation.
3. Extract the new ZIP. Move the extracted **EC-IPOMS-v0.7.6** folder into Documents. Do not copy it over the old project and do not use `ditto` to merge it with old files.
4. Open that new folder in VS Code. Open its terminal and run:

```sh
cd "$HOME/Documents/EC-IPOMS-v0.7.6"
docker info
docker compose version
```

Both Docker commands must succeed. You do not need to install PHP, Composer, MySQL or a separate Tailscale app on the host for this route.

### Windows host, only if this laptop will host its own installation

Install [Docker Desktop for Windows](https://docs.docker.com/desktop/setup/install/windows-install/) using its supported WSL 2/Linux-container setup. Follow Docker's current requirements and restart Windows if its installer requests it. Open Docker Desktop and wait for the engine.

Extract the folder under Documents, open PowerShell in it, and run:

```powershell
Set-Location "$HOME\Documents\EC-IPOMS-v0.7.6"
docker info
docker compose version
```

If this Windows laptop is only joining your shared system, skip all host installation steps and open the host's final HTTPS address instead. A separate installation has a separate database; copying the ZIP does not synchronize two hosts.

## 3. Find the host's current private IPv4 address

Connect the host to Wi-Fi first. On a Mac, this commonly prints the Wi-Fi address:

```sh
ipconfig getifaddr en0
```

If it prints nothing, read the IPv4 address from System Settings → Wi-Fi → Details → TCP/IP for the connected network. On Windows, run `ipconfig` and read the IPv4 address under the connected Wi-Fi/Ethernet adapter.

Use the host's real private address, such as `192.168.1.50`. The example below must be replaced with your result. Do not use `127.0.0.1`, a Docker `172.30.91.x` address, or a Tailscale `100.x` address. This address is needed for the initial local profile; the shared URL is created in step 5.

## 4. Initialize the fresh system once

### Mac

```sh
sh setup-fresh.sh --host=192.168.1.50 --owner-email=owner@example.com
```

### Windows PowerShell

```powershell
.\setup-fresh.ps1 -Address 192.168.1.50 -OwnerEmail owner@example.com
```

The script checks the folder, Docker, private address, port and network before generating the new installation. It builds the source, starts MySQL, runs migrations, generates private application keys and selects the owner mailbox, prepares the café menu and inventory definitions, and starts the local application and automatic mail worker. The default local HTTPS port is **8447**. Initial image and dependency downloads require internet access and can take several minutes.

Wait for the completed-installation message. The installer exports `ecipoms-local-ca.crt` for optional LAN-only use. If you are following this Tailscale guide, continue to step 5 before entering orders or changing account setup; you do not need to install that certificate on your phone for the eventual Tailscale HTTPS address.

Replace `owner@example.com` with the real business owner's mailbox. Only that mailbox can claim the first owner account. The installer creates private application/mail configuration and an installation marker; it does not seed owner or employee passwords. Configure the mail sender in section 7 before requesting account links.

Keep `.env` and `storage/private` private. Do not paste their keys or SMTP credentials into chat, screenshots or a repository. A fresh installation has a new database and identity; an **upgrade** instead preserves the existing configuration as described in the update guide.

If a first run is interrupted, keep the folder and volumes. The scripts deliberately stop on uncertain partial state instead of silently deleting data or regenerating keys. Follow the recovery table below. Do not remove the marker or run a second fresh initialization over the partial database.

## 5. Connect Tailscale and enable the shared HTTPS address

Create or use a Tailscale account you control. The tunnel runs inside Docker; this workflow does not require a Tailscale host app.

### Mac

```sh
sh setup-remote.sh
```

### Windows PowerShell

```powershell
.\setup-remote.ps1
```

1. The terminal prints an actual Tailscale sign-in link. Open that link in your browser, sign in, and connect the device. The requested device name is **ec-ipoms-fresh-host**. Use the generated link, not an old link from a prior installation.
2. Return to the terminal. The script reads the authenticated node's actual DNS name, preserves the new database and keys, and creates the remote profile.
3. If Tailscale prints a link requesting permission to enable Funnel/HTTPS, open it and approve it for your account. Funnel needs MagicDNS, HTTPS certificates and Funnel permission. If your tailnet is managed by someone else, that administrator must permit the feature.
4. If the script stops after asking for that permission, run the start command below once the permission is granted:

```sh
sh start-remote.sh
```

On Windows:

```powershell
.\start-remote.ps1
```

Successful activation prints:

```text
Shared EC-IPOMS address: https://<the-real-device-name>.<your-tailnet>.ts.net
```

That is the address to bookmark and share. Copy the exact actual URL from your terminal; the line above only illustrates its format. The new address can differ from your previous `ec-ipoms-host` address. Do not type the angle-bracket example into your browser.

If the initial login times out before remote profiles exist, finish the browser login and rerun `setup-remote` in the same folder. If the terminal says the remote profile already exists, use `start-remote` instead. Setup and everyday startup are different operations.

## 6. Open and verify the system

Configure the sender using section 7 first. Then:

1. Open the printed HTTPS address and choose **Set up Business Owner account**. Use the mailbox selected during setup. Follow its five-minute email link and choose your password.
2. Sign in with the username/password you just created. No `demoowner` password file is created by this release's fresh setup.
3. Staff choose **Create employee account**, follow their own email links and wait for the owner to approve their roles in **Staff access**.
4. Open the same HTTPS address on the intended cashier and kitchen devices. Test on the same Wi-Fi and, when remote sharing is intended, on mobile data. Each person uses their own account.
5. Review the menu and example drink sizes, receive actual stock with expiry dates, upload the real GCash QR and open the business day before taking payments.

Check the running services:

```sh
sh start-remote.sh --status
docker ps --filter label=com.docker.compose.project=ec-ipoms-fresh-063
```

For Windows:

```powershell
.\start-remote.ps1 -Status
docker ps --filter label=com.docker.compose.project=ec-ipoms-fresh-063
```

The expected long-running services are `db`, `app`, `mail-worker`, `remote-tunnel` and `proxy`. A running container or configured Funnel route is not by itself proof of outside-device reachability; the mobile-data check establishes that for your host.

## 7. Configure actual Gmail delivery

The fresh installation initially writes messages to a private local file sink. Registration, verification and forgotten-password flows are implemented, but actual inbox delivery needs a sender configured for this new installation.

The sender is configured **once for the installation**, not once per employee. You may reuse your previous Gmail sender and a still-valid Google App Password if you retained it privately. Otherwise enable Google 2-Step Verification and create a new App Password under that sender's Google account. An ordinary Gmail account password is not the SMTP App Password. Availability depends on the account's security and organization settings.

Open **the new folder's** `storage/private/worker.env` in VS Code. Change only these existing sender fields, adding a missing sender field once if necessary:

```dotenv
MAIL_TRANSPORT=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_ENCRYPTION=starttls
MAIL_USERNAME=your-actual-sender@gmail.com
MAIL_PASSWORD=your-actual-google-app-password
MAIL_FROM=your-actual-sender@gmail.com
MAIL_FROM_NAME=Eclissi Cafe
```

Replace the illustrative values with your real private sender details. Enter the 16-character App Password without Google's display spacing. Save the file. Preserve every existing database/key/epoch setting. **Do not copy the old installation's whole `.env`, `worker.env` or `storage/private` folder into this new installation.** They belong to a different database and encryption identity.

Recreate only the automatic worker so an editor's file replacement is remounted:

```sh
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/remote-compose.env -f compose.remote.yaml up -d --no-deps --no-build --pull never --force-recreate mail-worker
```

Check the configuration without sending:

```sh
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/remote-compose.env -f compose.remote.yaml exec -T mail-worker php bin/console.php mail-check --worker=/run/ecipoms/worker.env
```

These Docker commands also work in PowerShell. A valid result is a configuration check; it deliberately reports that connection/delivery were not tested.

Request a **new** owner or employee registration link from the homepage and wait for the automatic worker’s next cycle (normally within about one minute while online). Check the intended inbox and spam folder, open the link within five minutes and submit the password form. Confirm forgotten-password email separately with that account. You do not run a manual worker for every employee. The updated Compose profile supplies the active HTTPS origin to the worker; keep it consistent with the address staff use.

For aggregate queue status without exposing message contents:

```sh
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/remote-compose.env -f compose.remote.yaml exec -T mail-worker php bin/console.php mail-status --worker=/run/ecipoms/worker.env
```

After correcting a sender problem, request a fresh link instead of reusing an expired link. SMTP acceptance and actual inbox arrival are different observations. This package was not tested with your Gmail account or App Password.

## 8. Everyday start, stop and source changes

### Start on another day

Turn on the host, connect to the internet, open Docker Desktop, and return to the same new project folder. On Mac run:

```sh
sh start-remote.sh
```

On Windows run:

```powershell
.\start-remote.ps1
```

Use the same saved address. Do not rerun `setup-fresh`, regenerate keys, delete the Tailscale device, or delete its state volume for routine startup.

### Pause only public sharing

Mac: `sh stop-remote.sh`. Windows: `.\stop-remote.ps1`.

This disables the saved public route and leaves the containers/database running. Resume with `start-remote`.

### Stop the entire new stack

First complete the application's operational closing steps as appropriate. From the new folder run this on either platform:

```sh
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/remote-compose.env -f compose.remote.yaml stop
```

The containers, database and Tailscale identity remain stored. Start them again with `start-remote`. Avoid `down -v`, volume deletion and Docker reset/prune commands; those are not part of daily operation.

### After changing application source

This deployment packages the application into its Docker image. Saving PHP/JavaScript in VS Code does not immediately replace the running image. For ordinary source edits that do not require a database migration:

```sh
sh start-remote.sh --build
```

Windows:

```powershell
.\start-remote.ps1 -Build
```

Wait for healthy startup, then refresh the browser. CSS/JavaScript URLs include content hashes so the browser loads the new release's assets. Schema changes require their release's migration procedure, not a fresh setup. Do not run bare `docker compose up` in this folder: the retained base Compose file is development tooling, whereas these launchers select the intended fresh/remote model explicitly.

## 9. Recovery and useful diagnostics

| Message or symptom | Next action |
| --- | --- |
| Docker is unavailable | Open Docker Desktop and wait for its engine; rerun the same command. |
| Address rejected | Use the current host's private IPv4 address from step 3. No Docker-internal or Tailscale address. |
| Fresh project or volume already exists | Use the original new folder and `start-fresh`/`start-remote` if setup completed. If it did not complete, preserve state and inspect the error; do not delete markers or create another database silently. |
| Partially completed initialization | Keep the folder and volumes and retain the exact first failure. Do not run `keys` or reseed accounts manually. |
| Tailscale login timed out | Finish the browser sign-in. Rerun `setup-remote` if remote profiles do not exist; otherwise use `start-remote`. |
| Funnel permission requested | Open its actual approval URL, grant the account's required permission, then run `start-remote`. |
| New URL does not load immediately | Confirm host/Docker/tunnel are running and copy the exact printed URL. New public DNS records can take several minutes; then test from mobile data. |
| Old order or old approvals still appear | Check the URL. The new installation has a new database and normally a new hostname. An old tab can still point at the previous host. |
| Password from old installation fails | Use the account you created through this installation’s email link, or request Forgot your password. Fresh setup does not reuse old credentials. |
| Mail configuration valid but no message | Verify `MAIL_TRANSPORT=smtp`, recreate the worker, request a fresh email link, inspect inbox/spam and aggregate queue status. `mail-check` never sends. |
| App is unhealthy | Read the app logs below. Do not erase the database or run old repair ZIPs over this package. |

For an error during **initial fresh/local startup**:

```sh
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/lan-compose.env -f compose.fresh.yaml logs --tail=60 app
```

For an error **after remote profiles have been created**:

```sh
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/remote-compose.env -f compose.remote.yaml logs --tail=60 app
```

Share the error text if help is needed, not private profile contents or passwords. Keep this fresh folder at a stable path once initialized.

## 10. Verification scope

Read `docs/VERIFICATION_v0.7.6.md` for executed source checks and `docs/qa/v0.7.6/verification.json` for the recorded results. Earlier versioned QA reports are historical evidence and are not a claim that those environments were rerun for this ZIP.

This release's verification distinguishes native PHP/PDO SQLite behavior, browser-DOM tests, source syntax checks and preserved remote configuration tests from a real deployment. Your host still needs the first actual Docker build/MySQL startup, real Tailscale sign-in/Funnel activation, phone/remote-browser check and real Gmail delivery check. Those external actions cannot be pre-completed inside a downloadable ZIP.

The fresh account profile is for the requested classroom presentation. The customer payment summary is not a claim of BIR-authorized invoicing. Mailbox-verified owner setup, operational configuration and target-host acceptance must be completed on the intended installation.

## Primary references

Checked 19 November 2026 (Asia/Manila):

- Docker: [Install Docker Desktop on Mac](https://docs.docker.com/desktop/setup/install/mac-install/).
- Docker: [Install Docker Desktop on Windows](https://docs.docker.com/desktop/setup/install/windows-install/).
- Tailscale: [Funnel requirements and public access](https://tailscale.com/docs/features/tailscale-funnel).
- Tailscale: [Share a local development server with the internet](https://tailscale.com/docs/use-cases/application-testing/share-local-dev-server-with-internet).
- Google: [Sign in with app passwords](https://support.google.com/accounts/answer/185833).
