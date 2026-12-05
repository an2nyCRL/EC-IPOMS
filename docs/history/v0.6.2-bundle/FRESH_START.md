# EC-IPOMS v0.6.1 — separate clean classroom installation

**Existing installation? Use `UPDATING_v0.6.1.md` instead.** This page is only for a separate new installation.

**Start with `CLEAN_INSTALL.md` for this edition.** It uses the new `ec-ipoms-clean-demo` project and does not reuse the earlier failed `ec-ipoms-fresh-demo` database. Do not merge the extracted folders.

**Remote-access bundle:** For one shared system used from different homes, start with `REMOTE_ACCESS.md`. This page covers the initial local installation. After remote preparation, use `start-remote.sh` or `start-remote.ps1`; the fresh launcher will not switch the saved public origin back to LAN mode. Native Windows fresh scripts are also included in this revision.

This ZIP contains the complete revised v0.6.1 application, plus first-run installers for macOS/Linux and Windows with Docker. Start from this newly extracted folder. Your old EC-IPOMS folder and database remain separate; do not copy their `.env` or `storage/private` into this folder.

## 1. Start the new system

1. Open Docker Desktop and wait for the engine to run. First installation needs internet access to download Docker images and the dependencies pinned in `composer.lock`.
2. Connect your laptop and phone to the same network that permits device-to-device traffic. Keep the laptop awake. On Mac, find its IPv4 address in **System Settings → Wi-Fi → Details**. Use a stable/router-reserved address for the defense.
3. Open Terminal in this extracted `EC-IPOMS` folder. You can type `cd `, drag this folder into Terminal, and press Enter.
4. Run the following, replacing the example address with your laptop's actual Wi-Fi IPv4 address:

```sh
sh setup-fresh.sh --host=192.168.1.50
```

The default phone/laptop address will be `https://192.168.1.50:8445`, using your actual address. The installer checks for the separate project, database volume, network and port before beginning. It then builds the tools, creates new keys and schema, generates demo accounts, prepares local HTTPS, enables the automatic local-file mail worker. The first build may take several minutes.

The installer generates passwords and PINs locally. It never resets an existing database and does not import your previous orders or accounts. The project is `ec-ipoms-clean-demo`; the database volume is `ec-ipoms-clean-demo_ec_ipoms_mysql`. Its private Docker subnet is `172.30.87.0/24`, separate from the original LAN package's subnet. The default HTTPS port is 8445. An existing project or network conflict stops setup instead of deleting anything.

If 8445 is occupied, choose another unused port before the first run:

```sh
sh setup-fresh.sh --host=192.168.1.50 --port=8445
```

The installation contains the application, database, HTTPS proxy and automatic mail worker. Start it from the host computer. The classroom database uses development database principals; genuine business deployment still requires the original production/custody procedure.

## 2. Trust the HTTPS certificate

The installer copies the public certificate to `ecipoms-local-ca.crt` in this folder. Install this certificate on the laptop and each phone/tablet used for the demonstration. Keep Caddy's private key private; only this exported `.crt` is distributed.

**Mac:** Import it into Keychain Access, open the imported certificate, expand **Trust**, and trust this local CA. Authenticate with the Mac password if requested, then reopen the browser.

**Android:** Transfer the `.crt` to the phone. Search Settings for **Install a certificate**, choose **CA certificate**, and select the file. A common route is Security & privacy → More security settings → Encryption & credentials. Labels vary by device. Choose the CA option, not the Wi-Fi/client certificate option.

Open the exact printed `https://LAPTOP_IP:PORT` address on both devices. The page should open without a certificate warning. Allow Docker's incoming connections through the laptop firewall on your trusted LAN. Guest/university Wi-Fi may isolate devices. No router internet port-forwarding is needed.

The phone uses the laptop's LAN address; neither its own localhost nor a Docker container address will work. Certificate trust, network reachability and native phone PDF saving must be verified on your devices.

## 3. Sign in and load the cafe content

Open these generated files privately on the laptop:

- `storage/private/demo-owner-access.json`: username `demoowner` and its generated password.
- `storage/private/demo-access.json`: `employee1` and `employee2`, their individual passwords and six-digit PINs.

There is no shared universal password in this ZIP. The teaching owner’s simulated status appears in My account. It does not prove genuine owner hardware authentication or independent protected approvals.

Fresh setup now runs `prepare-cafe`. The supplied 91 variants and 19 flavors are ready automatically, and the exact eligible classroom profile includes the three authorized assumed pitchers. The four Unli packages use PHP 399/449 and PHP 429/479. No import/defaults dialog is required. Existing saved balances are not changed by catalog preparation; new ingredient records start at zero.

Sign in and review **Menu** for availability, prices and measured ingredients; receive any synthetic rehearsal stock explicitly through **Inventory**. **Receipt settings** already contains the user-supplied café name/address and a thank-you footer. New payment summaries use the owner-confirmed non-VAT status, omit VAT/TIN fields and include a compact “Not a tax invoice” footer. The system does not claim to have verified BIR registration. New refunds are deferred. Named diners, two-hour periods, refills, reporting and email flows remain; attendance is excluded.

## 4. Enroll the phone for personal PIN access

On the phone's browser, sign in as the teaching owner and open **My account → Device & PIN access → Enroll this browser**. Name the device, then select **Enroll and lock**. Select an employee and use that employee's generated PIN. Enrolling the laptop does not enroll the phone; each browser/origin has its own enrollment.

Add the working page to the phone home screen if desired. It is a browser shortcut; sales still require the laptop server.

For receipts, display a saved receipt QR on the laptop, scan it with the phone, and tap **Download PDF receipt** or **Open PDF preview**. Browser saving behavior varies. Downloaded files remain on the phone; retrieving a new copy requires a valid link and the running receipt service.

## 5. Later starts from the host

Open Docker Desktop, then from this same folder run:

```sh
sh start-fresh.sh
```

Read-only status:

```sh
sh start-fresh.sh --status
```

Use `start-fresh.sh` for this bundle. The original `start-lan.sh` and original development Compose files belong to other setup routes and use a different network configuration.

Keep the laptop, Docker, database and proxy running while people use EC-IPOMS or retrieve receipts. The phone and tablet open the saved address; startup and shutdown are managed from the host computer. Finish outstanding work and close the business day before shutting down. The website has no host power or POS service control page.

## 6. Email in this fresh installation

The automatic worker starts in **local file transport**. It writes private demonstration messages; it does not send them to Gmail. This is deliberate: the ZIP contains no real sender credentials and no live delivery has been tested.

For real Gmail delivery, configure the freshly generated `storage/private/worker.env` using `docs/MAIL_SETUP.md`. You may reuse your still-valid existing sender App Password. Copy only its sender/SMTP settings: `MAIL_TRANSPORT`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM`, and `MAIL_FROM_NAME`. Keep the new file's database settings, deployment epoch and outbox keys. Copying the entire old worker file would point to the wrong installation or keys.

After changing sender settings, restart only this new mail-worker through Docker Desktop. Then run this non-sending configuration check from the new project folder:

```sh
docker compose -p ec-ipoms-clean-demo \
  --env-file storage/private/lan-compose.env -f compose.fresh.yaml \
  exec -T mail-worker php bin/console.php mail-check --worker=/run/ecipoms/worker.env
```

Send a new authorized invitation and confirm arrival on your actual installation before claiming delivery. Employees do not need separate Google App Passwords.

## Interrupted setup and retained data

The installer stops on errors and preserves partial files/containers for diagnosis. It intentionally refuses an automatic reseed or key regeneration. Keep the folder, database and error output; do not run `down -v`, delete volumes, replace `.env`, or rerun seed commands to force success. A completed setup can be invoked again harmlessly; ordinary later starts use `start-fresh.sh`.

If startup succeeded but certificate export was temporarily unavailable, preserve the installation, wait for the proxy, then run:

```sh
docker compose -p ec-ipoms-clean-demo \
  --env-file storage/private/lan-compose.env -f compose.fresh.yaml \
  cp proxy:/data/caddy/pki/authorities/local/root.crt ./ecipoms-local-ca.crt
```

This copy is read-only with respect to the application. The setup-complete marker may remain absent after an interrupted run; it is not permission to reseed. Use the status helper and retain the error for review.

Keep the existing old project as your backup/reference. This new database intentionally starts with synthetic demo data. Never promote that demo database into live cafe operation.

## Verification boundary

The v0.6.1 source verification is in `docs/VERIFICATION_v0.6.1.md`. The following history does not establish current release acceptance. The original fresh-only bundle retained every v0.5.2 file byte-for-byte. This remote revision additionally updates the connection-help response/dialog and long-address wrapping; authentication, operations, receipt logic and existing migrations are retained. The prior application and fresh-only reports in `docs/qa/v0.5.2-verification.json` and `docs/qa/fresh-start-verification.json` are historical evidence. The corrected Apache startup and isolated clean-install checks are recorded in `docs/qa/clean-install-verification.json`; `docs/qa/remote-access-verification.json` is the earlier remote revision's historical report. These records do not establish an actual Docker image build/container run, physical Android test, SMTP delivery or genuine owner hardware authentication on your laptop.

The ZIP contains source, Docker definitions, migrations and locked dependency definitions. Docker obtains images and installs dependencies during the first build; this is not an offline bundle of prebuilt images.

References: [Docker Desktop networking](https://docs.docker.com/desktop/features/networking/), [Caddy local HTTPS](https://caddyserver.com/docs/automatic-https), [Apple certificate trust](https://support.apple.com/en-ca/guide/keychain-access/kyca11871/mac), [Android CA installation](https://arubanetworking.hpe.com/techdocs/VIA/oxygen/VIA%20User%20Guide/authentication/android-install-trusted-ca-and-user-certificates.html).
