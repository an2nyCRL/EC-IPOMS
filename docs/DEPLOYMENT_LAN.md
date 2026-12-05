> Current v0.7.2: see [the feature guide](RELEASE_v0.7.2.md), [update instructions](../UPDATING_v0.7.2.md) and [verification](VERIFICATION_v0.7.2.md). The older material below is historical context, not the current account or installation workflow.

# Open EC-IPOMS on café phones and tablets — v0.5.2

The server runs PHP, MySQL and the mail worker. An Android tablet runs the web interface in its browser and connects to that server over the café network. The tablet does not install MySQL or Docker. The server and router must stay on while the system is being used; they need not operate overnight when the café is closed and scheduled maintenance is not running.

This release supplies a standalone Docker LAN stack with Apache, a Caddy HTTPS proxy, a private database network, an automatic mail worker and persistent volumes. The configuration was validated and the actual Caddy-to-PHP HTTPS boundary was tested locally. Docker image execution, café router changes, Android certificate installation, hardware keys and tablet PDF downloads still require checks on the target equipment.

## 1. Finish the data-preserving upgrade first

Follow [UPGRADE_0.5.2.md](UPGRADE_0.5.2.md). Keep a restorable database backup and the matching private configuration, keys and epoch. Record the current Compose project name and actual database volume before changing stacks. In the previously shown development installation the project name is `ec-ipoms-development`; verify the current machine rather than assuming it.

```sh
docker compose ls
docker compose ps
docker volume ls
```

The existing database volume is normally `ec-ipoms-development_ec_ipoms_mysql`. A different project name selects a different volume and can make preserved data appear missing. Do not use `down -v`, delete/prune the volume, reseed an existing database or generate replacement application keys.

The base `compose.yaml` remains a loopback development setup. **Use `compose.lan.yaml` by itself**, not merged with the base file or a prior `compose.override.yaml`. That avoids inheriting the old loopback HTTP/database port mappings.

## 2. Choose the correct address and mode

The tablet connects to the **server/mini-PC LAN address and published HTTPS port**. Docker routes that connection to the app internally; the phone should not use the container's private `172.x.x.x` address. After configuration, **POS terminals → Connect a phone / tablet** displays the configured URL and QR. The screen is not a network reachability test.


Reserve a stable LAN address for the server in the router. Use the same authorized Wi-Fi or wired LAN for server and tablets. Guest Wi-Fi that isolates clients will prevent this connection.

For a teaching demonstration using the existing synthetic owner, a private IPv4 address is supported. The example below is illustrative; replace `192.168.1.50` with the server's actual LAN address. On macOS, find the connected interface's IP in Network settings; on Windows use `ipconfig` and the active adapter's IPv4 address. A tablet's `localhost` means that tablet, not the server.

For real owner authentication, use a stable DNS hostname resolving to the server. It must match the existing `WEBAUTHN_RP_ID`. Hardware credentials cannot simply be moved to a different RP ID. The helper rejects a non-demo hostname change before writing files. For a new real installation, choose the final hostname before owner bootstrap; for an existing real installation, retain its hostname and set up local DNS or complete a separately reviewed owner re-enrollment plan.

## 3. Prepare private LAN profiles

From the existing upgraded project with its app container running:

```sh
docker compose exec app php bin/console.php configure-lan --host=192.168.1.50 --project=ec-ipoms-development --demo=1
```

For a real installation already configured for `pos.cafe.example`, substitute that exact existing hostname and omit `--demo=1`. The example hostname must be replaced by a hostname the business actually controls/resolves. Port 8443 is the default; `--port=8443` makes it explicit.

The command writes `storage/private/lan-app.env` and `storage/private/lan-compose.env`. It copies the existing application configuration and keys, enables HTTPS checks, and sets one trusted proxy address. It does not touch the database, original `.env` or SMTP worker file. Existing LAN profiles are protected against accidental overwrite; `--replace=1` creates private backups before replacing only these derived profiles.

Review the derived files locally. For this Docker stack, MySQL must be reachable as service `db`, port 3306. Preserve the installed database/user/password; a DSN pointing to `127.0.0.1` inside a container targets that container, not MySQL. The worker's existing `storage/private/worker.env` must also use a reachable DSN and matching outbox key/epoch. Do not post these files in chat or source control.

If the installed database uses custom MySQL credentials, set the matching `ECIPOMS_MYSQL_ROOT_PASSWORD`, `ECIPOMS_MYSQL_USER` and `ECIPOMS_MYSQL_PASSWORD` in the private `lan-compose.env` as needed for container initialization/health checks. The supplied defaults belong only to the existing local development setup. Changing container environment values does not reset an existing MySQL account's password. Use proper restricted runtime and worker principals before actual business operation.

`--demo=1` does not create an owner, reset a password or grant real owner rights. The existing explicit `DEMO_OWNER_SHOWCASE=1` safeguard and exact synthetic owner identity are additionally required. Real owner accounts retain hardware authentication. A real release must use production settings with demonstration flags off.

## 4. Review and start the LAN stack

Check service and volume names without dumping secret environment values:

```sh
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml config --services
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml config --volumes
```

Stop old application and worker processes first so there is one active mail schedule and one write-serving release. Keep the MySQL volume. If the old override defines a mail worker, stop it too:

```sh
docker compose stop app
```

If `docker compose ps` also lists the old `mail-worker` service, stop that old worker before starting the standalone stack:

```sh
docker compose stop mail-worker
```

Then start the reviewed standalone stack:

```sh
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml up -d --build
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml ps
```

Expect `db`, `app`, `mail-worker`, and `proxy`. MySQL must be healthy. Only the HTTPS proxy is published to the host. The fixed private subnet `172.30.85.0/24` must not conflict with an existing Docker/VPN network. If it conflicts, change the subnet, proxy address and derived `TRUSTED_PROXY_IPS` together before starting, and repeat the security checks.

The LAN app stores runtime files in `ec_ipoms_runtime`; it does not erase the original host `storage/`. Keep that original directory backed up, including owner recovery material, credentials needed for the demonstration and existing operational exports. The application cryptographic keys are preserved in the private LAN configuration. Database records remain in the original database volume. The worker mounts its own private configuration and mail-sink storage; it does not receive the application configuration. Do not copy private recovery keys into a publicly served folder.

Allow inbound TCP 8443 only on the trusted café LAN in the host firewall. Do not configure internet port forwarding to this demonstration stack. Real remote access requires a separately reviewed deployment.

## 5. Trust the local HTTPS certificate on each authorized device

Caddy creates a local certificate authority in its persistent data volume. Copy **only its public root certificate**:

```sh
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml cp proxy:/data/caddy/pki/authorities/local/root.crt ./ecipoms-local-ca.crt
```

Transfer that certificate through a controlled local method. Never distribute `root.key` or the Caddy data volume. On the Android device, use its security/credentials settings to install the certificate as a trusted CA; the exact Settings labels vary by Android version and device management policy. Install it on the server's browsing device too if that device will open the POS. This is an explicit trust decision for the business-controlled server.

Open the exact configured URL, for example:

```text
https://192.168.1.50:8443
```

For a hostname setup, ensure every device resolves the configured hostname to the server first. The page must open with a trusted HTTPS connection, not a bypassed certificate warning. Replacing the Caddy data volume changes its CA and requires a new trust installation; preserve that volume in the deployment backup plan.

## 6. Enroll the tablet and use personal employee PINs

On the tablet browser, an authorized owner signs in and enrolls that browser through **POS terminals**. Enrollment signs out the owner. The employee then selects their own account and enters their personal six-digit PIN. Enroll each device/browser separately. Private browsing, clearing site data or changing origin can remove the enrollment token and require enrollment again.

Use **Lock / switch staff** when another person takes over. The PIN session locks after two idle minutes. Real owners still use their own hardware authentication, and a PIN cannot unlock owner-only administration. Supported hardware key/USB/NFC behavior must be checked on the selected tablet and browser.

The interface includes narrow-screen navigation, filters, scrollable tables and a mobile cart. Source DOM checks and static layout inspection were completed; an actual Android/browser acceptance check remains required.

## 7. Verify the running installation

```sh
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml exec app php bin/console.php doctor
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml exec app php bin/console.php audit-check
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml exec mail-worker php bin/console.php mail-check --worker=/run/ecipoms/worker.env
docker compose --env-file storage/private/lan-compose.env -f compose.lan.yaml exec mail-worker php bin/console.php mail-status --worker=/run/ecipoms/worker.env
```

`mail-check` validates configuration without connecting to SMTP or sending a message. The worker loop attempts due messages every 60 seconds while the container runs. The user previously reported receiving an invitation through their own Gmail setup; this revision did not access or retest those credentials. Send a fresh invitation to an intended test recipient during deployment and confirm arrival, verification and expiry. Do not start an extra cron/Task Scheduler worker for the same installation without reviewing duplicate scheduling.

In an isolated acceptance environment, demonstrate one sale and PDF download on the tablet, then two separate paid Unli groups at one table with distinct timers and correct side entitlements. Do not fabricate test sales in the live business ledger. Any live acceptance transaction must be genuinely business-authorized. Download both an authorized staff PDF and a privacy-reduced customer copy; no printer is required. Restart containers and verify the same records, worker and certificate persist. Perform a backup-and-restore drill to a separate environment before café use. Record the device, browser, server address, test date and result in the RTM deployment-evidence rows.

## Deployment inputs still needed

- Actual host OS/specification, reserved LAN address, hostname/DNS and Wi-Fi arrangement.
- The existing Compose project/volume identity and private database credentials, reviewed locally.
- Real owner accounts/hardware and business-controlled email sender.
- Confirmed stock units, recipes, serving quantities and actual starting counts.
- Actual TIN/VAT status and the approved invoice registration/serial details before business use. The user-supplied seller name/address are already in the marked defense profile.
- Tablet/browser model and PDF-download acceptance. No receipt printer is required.

References: [Docker Compose merge rules](https://docs.docker.com/compose/how-tos/multiple-compose-files/merge/); [Caddy local HTTPS and trust](https://caddyserver.com/docs/automatic-https); [Caddy reverse proxy headers](https://caddyserver.com/docs/caddyfile/directives/reverse_proxy). Consult the current official device documentation for its certificate installation procedure.


## 8. Daily start, home-screen shortcut and power

The source includes `start-lan.sh` (macOS/Linux shell) and `start-lan.ps1` (PowerShell). After the one-time transition above, run `./start-lan.sh` or `.\start-lan.ps1` from the project directory. Use `--build` / `-Build` after a source update and `--status` / `-Status` for a read-only service summary. Each helper requires the prepared private profiles, a running Docker daemon and the existing project MySQL volume. The shell refuses invalid project names and extra options. These helpers do not reset data, install Docker or configure remote host access.

Add the loaded page to the Android home screen through the browser menu. The supplied web manifest is a standalone shortcut; no offline order queue or sales service worker is installed. The app and database remain on the host.

Keep the host and router powered on during trading. `restart: unless-stopped` handles container restarts after the Docker daemon starts; a deliberately stopped container stays stopped. On Docker Desktop, enable startup at user sign-in if appropriate and verify it on the actual host. Start the saved installation from the host computer. The tablet uses its browser to open the configured address and cannot power on the host or start Docker Desktop.

Official deployment references: [Docker Desktop networking](https://docs.docker.com/desktop/features/networking/), [publishing ports](https://docs.docker.com/get-started/docker-concepts/running-containers/publishing-ports/), [automatic container restart](https://docs.docker.com/engine/containers/start-containers-automatically/), and [Docker Desktop settings](https://docs.docker.com/desktop/settings-and-maintenance/settings/). Checked 18 November 2026.

## 9. Retired POS Controls and receipt availability

The v0.6.2 stack runs `db`, `app`, `mail-worker` and `proxy`. Only the proxy publishes the configured HTTPS port. No service receives the Docker socket, and no separate control web service runs. The tablet, employee PIN and customer receipt features use the normal application.

Existing control profiles and historical migration records are preserved by the safe upgrade. Their old enable marker does not select an overlay, and old control-path files are inert. Follow [TABLET_CONTROLS.md](TABLET_CONTROLS.md) for the updated host startup and retirement notes.

Receipt links require the host, application, database and network to be available. Files already downloaded remain on the customer's device. Verify the actual Android QR/PDF behavior, host reboot, certificate trust and retained records on the target hardware.
