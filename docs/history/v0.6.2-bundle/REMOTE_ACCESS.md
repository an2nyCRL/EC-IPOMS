# Current revision note

For an existing running v0.5.2 or v0.6.0 clean installation, apply [UPDATING_v0.6.1.md](UPDATING_v0.6.1.md); preserve its saved remote profile and URL. Current verification is [docs/VERIFICATION_v0.6.1.md](docs/VERIFICATION_v0.6.1.md). This remote guide retains the existing connection workflow; older evidence below remains historical.

# One shared EC-IPOMS system from different homes

Run the server on **one hosting laptop**. Everyone else opens its shared HTTPS address in a browser and signs in with an individual EC-IPOMS account. The host contains the one shared database. A Windows classmate using the system as a client does not install Docker, Tailscale, PHP, MySQL or a certificate.

This bundle adds Tailscale Funnel to the existing EC-IPOMS application. It provides a public address shaped like `https://device.tailnet.ts.net`. That is an example of the address format, not an activated address. The setup reads the real hostname from your authenticated tunnel. Keep that device identity and its state volume to retain the address.

**Prepared here:** source, Mac/Linux and Windows scripts, network definitions, preservation checks and local integration tests. **Required on the host:** Docker startup, genuine Tailscale sign-in/permission and an outside-device connection test. No account, credential or live public endpoint has been created for you.

## Choose the hosting laptop

Your MacBook can remain the host while your Windows classmates connect from home. Alternatively, one Windows laptop can host it using the PowerShell scripts below. Choose one host for the shared demonstration; separate installations create separate databases.

The host needs Docker Desktop running Linux containers, internet access and sufficient free space for the images/build. The first build downloads dependencies. Keep it awake while people use EC-IPOMS. The tunnel runs in Docker; no separate native Tailscale installation is required by these scripts.

This convenient route is restricted to the explicitly marked fresh teaching database. Its owner is a disclosed simulation and its invoice samples remain demonstrations. A real owner enrollment or live-billing configuration is refused by remote setup because changing a real WebAuthn hostname requires a separate reviewed plan.

## A. This corrected edition starts a new installation

Start with `CLEAN_INSTALL.md`. Extract into a new folder and use the dedicated `ec-ipoms-clean-demo` project. The previous `ec-ipoms-fresh-demo` database and folder remain separate; this edition is not an in-place update to that project. Stop the old group in Docker Desktop if needed to free resources, without deleting its data.

The clean installer uses its own database volume and `172.30.87.0/24` Docker subnet, with local HTTPS port 8445. It generates fresh keys/accounts. After it completes, remote activation retains this **new clean installation's** database, profiles and credentials. It does not reseed them.

## B. If this is a new host installation

Extract the complete ZIP into a new folder, open Docker Desktop and wait for its engine. Open a terminal in the extracted `EC-IPOMS` folder.

The fresh installer first establishes the local teaching stack. Supply this host's actual private Wi-Fi/Ethernet IPv4 address. On Mac, find it in System Settings → Wi-Fi → Details. On Windows, run `ipconfig` and use the IPv4 address of the active Wi-Fi/Ethernet adapter. Do not use an address from a Docker/vEthernet adapter.

### Mac/Linux host

Replace the example address before running:

```sh
sh setup-fresh.sh --host=192.168.1.50
```

### Windows host

Open PowerShell in the extracted project folder. Replace the example address:

```powershell
.\setup-fresh.ps1 -Address 192.168.1.50
```

The scripts target Windows PowerShell 5.1-compatible syntax and also run under PowerShell 7. If your Windows policy blocks downloaded scripts, review/unblock the downloaded project scripts before running them. Do not change an institution-managed policy; use an approved host. Native Windows policy and NTFS behavior still require a host check.

The fresh setup creates its own database, new keys, two employee accounts/PINs, a teaching owner and local-file email worker. Credentials are generated locally in:

- `storage/private/demo-owner-access.json` — `demoowner` and its generated password.
- `storage/private/demo-access.json` — employee usernames, passwords and PINs.

Keep those files private. The previous example password does not carry over to a fresh database.

If you will proceed directly to remote access, you do not need to install the exported local CA on every classmate's device. The remote endpoint has its own public HTTPS certificate. The local certificate is relevant only when you deliberately use the LAN address.

## C. Enable remote access on the host

### Mac/Linux

```sh
sh setup-remote.sh
```

### Windows

```powershell
.\setup-remote.ps1
```

The script first checks the existing configuration and database without changing business records. It rejects unfinished work, a mismatched installation, missing saved data or real owner enrollment. It then starts the dedicated tunnel container.

1. Tailscale prints its actual sign-in URL in the host terminal. Open that URL and sign in to an account you control. Do not paste login URLs or account credentials into a public chat. The command waits up to two minutes; if it times out, complete sign-in and rerun `setup-remote` in the same folder.
2. The script reads the authenticated node's real hostname and creates derived remote profiles. It retains the original application/LAN profiles and any historical control metadata, database credentials, deployment epoch, encryption keys and Gmail worker settings.
3. The app and proxy restart under the shared hostname. If Funnel prints a permission link, open it and approve the required HTTPS/Funnel settings. Then run `start-remote` below to complete activation. The package cannot grant provider permissions on your behalf.
4. The script verifies the reported Funnel route and prints **Shared EC-IPOMS address: https://...ts.net**. Copy that exact address. A printed configured route is still not a substitute for the outside-device check in section E.

An already prepared `setup-remote` run does not rewrite keys/profiles or repeat setup. Use `start-remote` after preparation, including when provider permission was granted after the first attempt.

### Start or resume the prepared server

Mac/Linux:

```sh
sh start-remote.sh
```

Windows:

```powershell
.\start-remote.ps1
```

For a source update that needs a Docker image rebuild, add `--build` on Mac/Linux or `-Build` on Windows. Ordinary later starts reuse the built images.

Startup is managed from the host computer. Keep Docker and the saved tunnel running; the website has no separate POS control page. A legacy control marker or stopped-state record cannot pause the updated application.

## D. What your Windows classmates do

Send them only the actual shared HTTPS address and arrange their individual EC-IPOMS account access. Do not send the host's private settings or tunnel state.

They open the address in an up-to-date browser such as Edge, Chrome or Firefox, then sign in. They can be on a different home connection or mobile data. All users access the same server and database.

For personal PIN use, the owner must enroll each browser through **POS terminals → Enroll this browser** at the new HTTPS address. An enrollment made at the old LAN address is separate. Existing account passwords/PIN hashes remain in the database; creating a new origin does not require new employee accounts.

After first installation, the owner should complete the café content setup:

The v0.6.1 fresh setup/updater prepares the supplied café menu and current payment-summary details automatically. Open **Menu** to review/edit items and measured ingredient recipes. Open **Inventory** to receive rehearsal stock with a supplier and optional receipt photo. There is no import/defaults screen. Use the supplied PHP 399/449 and PHP 429/479 Unli packages.

New customer copies are itemized payment summaries with one compact “Not a tax invoice” footer; the owner-confirmed non-VAT status is recorded without claiming BIR registration verification. Genuine owner authentication and individual employee accounts/PINs remain. Optional browser enrollment is under **My account → Device & PIN access**.

## E. Verify it from another internet connection

Ask one classmate on their home internet, or use your phone with Wi-Fi turned off:

1. Open the exact shared address. Confirm it shows EC-IPOMS with a valid HTTPS connection, not a warning page.
2. Sign in with an individual account. Confirm the host and classmate see the same test record after refreshing.
3. If using PINs, enroll that browser and test its own employee PIN.
4. Complete one synthetic order/payment. Display the current receipt QR, scan it on the remote phone and use **Download PDF receipt**.
5. Finish outstanding work, release dining groups and close the business day. During a planned host restart, verify that the saved database and shared address return unchanged. Receipt retrieval requires the application to be running.

New receipt QR links use the shared hostname. A previously downloaded PDF or previously generated QR retains whatever address it originally contained; generate/reopen the sharing link through the running remote installation for current access.

The QR opens the receipt page, where the user chooses Download or Preview. Browsers control saving behavior; an automatic forced download immediately on every camera scan is not guaranteed.

## Status and stopping public sharing

Read-only status:

```sh
sh start-remote.sh --status
```

```powershell
.\start-remote.ps1 -Status
```

Pause only the public EC-IPOMS route:

```sh
sh stop-remote.sh
```

```powershell
.\stop-remote.ps1
```

This checks and disables only the saved route. It does not delete the database, keys, accounts or tunnel identity, and it does not run a global Funnel reset. It leaves Docker and the application containers running. Resume sharing from the host with `start-remote`.

After remote preparation, use the remote launchers. The fresh LAN launcher refuses to silently switch the application back to its old origin.

The phone and tablet use the browser as clients. Turn on the host laptop, start Docker Desktop and restore a paused public tunnel from the host. No power or service-control feature is exposed by the website.

## Email

Remote access and email delivery are separate. A previous matched Gmail worker configuration is retained. A brand-new fresh installation starts with private local-file email until you configure a real sender.

Edit only the sender/SMTP fields in the existing `storage/private/worker.env`, following `docs/MAIL_SETUP.md`. Retain its database settings, deployment epoch and outbox keypair. No Gmail App Password is shipped or generated. Restart the existing mail-worker after changing sender settings.

Non-sending configuration check for the remote stack:

```sh
docker compose -p ec-ipoms-clean-demo --env-file storage/private/remote-compose.env -f compose.remote.yaml exec -T mail-worker php bin/console.php mail-check --worker=/run/ecipoms/worker.env
```

That command also works in PowerShell as one line. A successful configuration check does not establish SMTP authentication or inbox delivery. Send a newly authorized invitation and confirm receipt on your host before claiming email delivery. One café sender configuration serves employee invitations; employees do not each create a sender App Password.

## Interrupted setup and common messages

| Message or observation | Action |
|---|---|
| Sign-in timed out before remote profiles were created | Finish the browser login, then rerun `setup-remote` from the same folder. |
| Remote configuration already exists | Use `start-remote`, preserving the saved profiles and tunnel state. |
| Funnel needs permission | Follow its actual permission link, approve in your account, then use `start-remote`. |
| Public address does not open | Keep host/Docker/internet running; check status and provider permission, then test from another network. |
| Real owner or unfinished operation detected | Complete the indicated workflow. Do not bypass the guard by editing identity records. |
| Database or tunnel volume missing | Stop and recover the saved volume. Do not create a blank replacement or new node to hide the error. |
| Hostname/node identity changed | Preserve all data and review the change. Browser enrollment, owner RP IDs and old receipt links depend on the canonical hostname. |
| Unrelated tunnel route found | Review that route; the script intentionally does not reset or overwrite it. |

Tailscale Funnel remains a provider-dependent demonstration route with bandwidth limits. The URL stays associated with its saved device identity/name; deleting/renaming the device or tailnet can change it. A laptop demonstration is available while its host and services are running. Always-on business hosting is a separate deployment decision.

## Verification and sources

See `docs/qa/clean-install-verification.json` for this corrected clean bundle. `docs/qa/remote-access-verification.json` records the earlier remote revision as historical evidence, not a new live deployment test. Native PHP/PDO SQLite preservation, actual Compose model parsing, actual Caddy local HTTP routing, source UI interactions and actual shell/PowerShell orchestration with fake Docker/provider commands are recorded separately.

Not established by those tests: a real Docker image build/run, native Windows/NTFS behavior, Tailscale sign-in/permission, an activated public endpoint/public TLS, outside-network browser access, real QR/PDF saving or Gmail delivery. The previous v0.5.2 reports remain historical application evidence; they were not rerun in full for this remote bundle.

Official references checked for this revision:

- [Tailscale Funnel requirements and public access](https://tailscale.com/docs/features/tailscale-funnel)
- [Funnel CLI, background operation and HTTPS proxy](https://tailscale.com/docs/reference/tailscale-cli/funnel)
- [Stable public development URL](https://tailscale.com/docs/use-cases/application-testing/share-local-dev-server-with-internet)
- [Funnel examples and stable device names](https://tailscale.com/docs/reference/examples/funnel)
- [Docker configuration](https://tailscale.com/docs/features/containers/docker/docker-params)
- [Pinned Tailscale source release](https://github.com/tailscale/tailscale/releases/tag/v1.104.7)
