# EC-IPOMS v0.6.1 — clean installation

**Already using `ec-ipoms-clean-demo`?** Keep its original folder, private configuration and database. Follow [UPDATING_v0.6.1.md](UPDATING_v0.6.1.md), which backs up the existing installation and applies migration 008. This clean-install guide creates a separate new installation and does not transfer existing records.

Use this complete source ZIP in a **newly extracted folder**. It creates a new classroom database and new locally generated login credentials. It includes the existing EC-IPOMS application and the remote-access scripts; no older ZIP or repair file is needed.

## Historical context: the earlier failed fresh installation

| Setting | Previous failed fresh setup | This clean setup |
|---|---|---|
| Docker project | `ec-ipoms-fresh-demo` | `ec-ipoms-clean-demo` |
| MySQL volume | `ec-ipoms-fresh-demo_ec_ipoms_mysql` | `ec-ipoms-clean-demo_ec_ipoms_mysql` |
| Private Docker network | `172.30.86.0/24` | `172.30.87.0/24` |
| Default local HTTPS port | `8444` | `8445` |
| Accounts, passwords and PINs | Previous installation | Newly generated on this host |

The earlier folder, database and credentials stay separate. The new install does not import their records. These internal Docker addresses are not the addresses you give a classmate. On the local network, use the host laptop's real private IPv4 address and port 8445. Across different homes, use the actual public HTTPS hostname printed by remote setup.

The Apache startup defect has been corrected: `/etc/apache2/ports.conf` remains present and empty because the application site already declares `Listen 8080`. The Docker build now runs `apache2ctl -t` and fails the build if that configuration is invalid.

## 1. Prepare the host

1. In Docker Desktop, stop the old **ec-ipoms-fresh-demo** group if it is still running. Stopping is enough; this guide does not require deleting its database or containers.
2. Extract this ZIP into a new directory, such as `EC-IPOMS-Clean`, and open the `EC-IPOMS` folder inside it. Do not merge it with the previous folder or copy `.env`, `storage`, `vendor` or private credentials from the old installation.
3. Open Docker Desktop and wait until its engine is running. A Windows host must use Linux containers. The first build needs internet for Docker images and the locked Composer dependencies.
4. Find the hosting laptop's actual private Wi-Fi/Ethernet IPv4 address. On Mac, use **System Settings → Wi-Fi → Details**. On Windows, run `ipconfig` and read the active Wi-Fi/Ethernet adapter. Ignore Docker/vEthernet adapter addresses. The sample below is only an example.
5. Open Terminal/PowerShell in this new `EC-IPOMS` folder. On Mac, type `cd `, drag the folder into Terminal and press Enter.

Only the hosting laptop runs these commands. Classmates who use the shared remote address need only a browser and their own EC-IPOMS account.

## 2. Create the new installation

### Mac/Linux

Replace `192.168.1.50` with the host's actual private IPv4 address:

```sh
sh setup-fresh.sh --host=192.168.1.50
```

### Windows host

In PowerShell, replace the sample address:

```powershell
.\setup-fresh.ps1 -Address 192.168.1.50
```

If downloaded scripts are blocked, review and unblock these project scripts using your normal Windows policy; do not change an institution-managed policy. The scripts use PowerShell 5.1-compatible syntax. Native Windows, NTFS policy and Docker Desktop operation must still be checked on the host.

Wait for **Fresh teaching setup completed**. The installer applies the schema through migration 008, creates fresh classroom accounts and matching application/worker keys, and configures local HTTPS and the automatic mail worker. It also enables authenticated POS control services by default. The image build retains its Apache configuration gate; application health checks remain enabled.

The installer now runs **`prepare-cafe` automatically** after account creation. It prepares the supplied 91 menu variants and 19 flavor choices, including the ₱399/449 and ₱429/479 Unli packages, five-piece basket at ₱248, and six-/eight-piece chicken boxes at ₱480/780. An eligible untouched classroom installation also receives the previously authorized three pitcher assumptions, giving 94 supplied/classroom variants. Recipe notes retain the distinction between supplied facts and assumptions.

This step adds no stock. The original classroom seed retains its explicitly synthetic opening balances, while newly introduced portion ingredients start at zero. Record a receiving entry for the ingredients you intend to use in a kitchen demonstration. Do not present classroom balances or recipe assumptions as measured shop inventory.

The local address is normally `https://YOUR_ACTUAL_LAPTOP_IP:8445`. If you want local-network access, install the exported public `ecipoms-local-ca.crt` on the authorized laptop/phone as explained in `FRESH_START.md`. Do not distribute a private CA key.

If you are proceeding directly to remote access, continue to step 3. Remote clients use the public HTTPS certificate and do not need this local CA.

## 3. Enable the shared address for different homes

Run this on the same host, from the same new folder, after fresh setup completes.

Mac/Linux:

```sh
sh setup-remote.sh
```

Windows:

```powershell
.\setup-remote.ps1
```

Open the real Tailscale sign-in link printed by the script and sign in using an account you control. Approve Funnel if it presents a permission link. If the sign-in times out before remote profiles are created, finish sign-in and rerun `setup-remote`. If the script says remote profiles already exist, use `start-remote` after completing permission.

The successful route setup prints **Shared EC-IPOMS address: https://...ts.net**. Share that exact address. It is a hostname, not a Docker-generated public IP. No actual public address, provider account or credential is included in this ZIP. Keep the host laptop, Docker and internet running while others use it.

Verify the printed address using your phone on mobile data or a classmate's separate home connection. Confirm the login page, sign in with an individual account and check that a synthetic test record appears on both devices. A configured route alone does not prove outside-network access.

## 4. Read the new login credentials

Use a local text editor to open:

- `storage/private/demo-owner-access.json` — the `demoowner` username and newly generated password.
- `storage/private/demo-access.json` — `employee1`, `employee2`, their passwords and their separate six-digit PINs.

Use these new values. Old passwords and PINs belong to the old database. Keep both files private. The teaching owner’s authentication status remains explained in **My account**; it is not real owner hardware enrollment. Real owner protection, password recovery and hardware-key custody have not been removed by the cleaner header.

On the final HTTPS address, sign in as `demoowner` and review these screens:

1. **Menu.** The supplied catalog is already prepared. Owners add or edit items directly, and maintain ingredient usage, flavors and refill portions in the relevant tabs. Ordinary menu edits do not need a second-owner proposal. Operators can change availability. Confirm missing business quantities before actual operation; paid order details remain unchanged by later edits.
2. **Point of sale.** Choose Food or Drinks to see relevant categories. Meal groups belong to Food; hot/cold and solo/pitcher filters belong to Drinks. Secondary filters appear only when the current category actually has multiple relevant choices. The All tab keeps the broad view simple.
3. **Inventory.** Create any appropriately named item with a base unit and reorder level; no category selection is required. Receive test quantities using an existing supplier or a typed supplier name. A JPEG/PNG/WebP receipt photo is optional and is retained privately for owner review. The system generates its own internal receiving reference.
4. **Receipt settings.** The Payment summary settings page already contains the supplied café name and address. Edit only the café identity and thank-you message if needed. Order number, date, lines, discounts, payment and change come from the saved transaction. This customer summary is not a tax invoice; the owner-confirmed non-VAT status is recorded, and buyer TIN/address is not part of this ordinary checkout. Official invoice registration and identifiers remain separate deployment details.
5. **My account → Device & PIN access → Enroll this browser** on each café-controlled phone/tablet that will use personal employee PINs. Enrollment belongs to that browser and final HTTPS origin. A customer or remote classmate can use ordinary account sign-in without turning their personal browser into a staff PIN terminal.

There is no manual catalog-import or defaults step in the simplified Menu page. If a modified installation reports a recipe/name conflict, read the setup summary and resolve it in Menu instead of rerunning seed commands. The automatic setup preserves custom rows and later edits; an existing catalog can therefore have a different total from 91 or 94.

The system retains its two main profiles, individual employee identities, named two-hour Unli diners, multiple paid groups at one table, receiving/counting, orders/payments/kitchen work and operational reporting/closing. Register each Unli diner and start their own clock at actual initial handoff. PWD/Senior Citizen discounts retain evidence and review checks; the system does not certify government IDs. New refunds are deferred and historical financial records remain. Attendance remains excluded.

Staff open saved customer copies directly from **Order history** and can download a PDF without entering a receipt access code. **Share customer QR** gives the customer an expiring link to the reduced saved copy without an account. The phone page presents Download/Open actions; the browser controls the final save or preview dialog.

## 5. Later starts

Once remote setup has prepared the shared address, use:

```sh
sh start-remote.sh
```

or on Windows:

```powershell
.\start-remote.ps1
```

Use `--status` or `-Status` for a read-only status check. Use `stop-remote` to pause only the saved public route. The tablet's `/control` page can start/stop the existing POS sales service while the host services remain running. It cannot switch on a powered-off laptop or launch a stopped Docker Desktop.

If you have not configured remote access, use `sh start-fresh.sh` or `.\start-fresh.ps1` for the saved LAN installation instead. After source revisions, use the appropriate reviewed upgrade procedure; a plain restart is not a substitute for a required database migration.

Do not run the fresh installer again to reset passwords or start a second copy of the same clean project. It intentionally refuses to overwrite an existing installation. Keep using the same extracted folder and Docker volumes for the shared demonstration.

## 6. Email is a separate one-time sender setup

A new install uses private local-file email until you configure a real sender. Follow `docs/MAIL_SETUP.md` and edit only the new `storage/private/worker.env` sender/SMTP fields. You can reuse your existing Gmail sender/App Password if it is still valid. Keep the newly generated database settings, deployment epoch and outbox keys; do not copy the whole old worker file. Restart this new project's mail worker after changing sender fields.

Each employee uses their own receiving email address. They do not create a Gmail App Password for the café's sender. No sender secret is included, and no Gmail delivery from this clean installation has been tested here.

## If any step fails

Keep the new folder and the full error output. Do not delete the database or regenerate keys to hide the error. For an unhealthy app, collect:

```sh
docker logs --tail 80 ec-ipoms-clean-demo-app-1
```

That command also works in PowerShell. Share the relevant error output, not `.env`, private JSON credentials, worker configuration, tokens or provider sign-in links.

## Verification boundary

See the current [TESTING.md](docs/TESTING.md), [RELEASE_VERIFICATION.md](docs/RELEASE_VERIFICATION.md) and matching evidence for v0.6.1 service, route, UI and upgrade checks. The earlier `docs/qa/clean-install-verification.json` is historical: it records reproduction of the missing-Apache-file failure and the corrected native Apache configuration, together with its original Compose/mock-command scope. It must not be relabeled as a new v0.6.1 Docker deployment test.

A real Docker image build/run, host-specific Windows/Mac behavior, physical phone access, provider sign-in/public endpoint and SMTP delivery still require verification on the hosting laptop. The ZIP is source plus build definitions and locked dependencies; it is not an offline archive of prebuilt Docker images.
