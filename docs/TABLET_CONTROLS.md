# Start EC-IPOMS from the host computer

POS Controls were removed in v0.6.2. The website no longer offers Start, Stop or Restart commands, and the stack no longer installs a Docker control runner. The tablet and phone remain browser clients of the same application and database.

## Normal startup

Turn on the host laptop or café server, open Docker Desktop or start Docker Engine, and run the saved launcher from the existing project folder:

| Installation | Windows PowerShell | macOS/Linux |
|---|---|---|
| Fresh LAN setup | `.\start-fresh.ps1` | `sh start-fresh.sh` |
| Shared remote setup | `.\start-remote.ps1` | `sh start-remote.sh` |
| Original LAN setup | `.\start-lan.ps1` | `sh start-lan.sh` |

Open the exact saved HTTPS address on each authorized phone or tablet. The host, Docker, database, proxy and relevant network connection must remain running while people use EC-IPOMS or retrieve a receipt. The mail worker remains a separate automatic service. A downloaded PDF remains available in the customer's device storage even when the server is off.

Before shutting down the host, finish or cancel pending work, record and settle observed leftover penalties, release dining groups and close the business day. Then stop the installation through the host's approved Docker procedure. A browser cannot start a powered-off computer or launch stopped Docker Desktop. Remote access also requires the saved tunnel and the host's internet connection.

## Updating an installation that had controls

Use the v0.6.2 safe upgrade procedure in the existing folder. It identifies the saved Compose project, disables restart and stops only that project's old `control-runner` and `control-web` containers, and recreates the normal app/proxy routing. It retains the database, receipt storage, session storage, email worker credentials, tunnel identity and original address. It does not delete Docker volumes.

Old `control.*` private profiles and migration 007 tables are historical records. Keep them with the protected installation backup. New launchers ignore the retired enable marker; an old stopped admission flag cannot pause the updated application. Compatibility files at the old control paths are inert so a folder merge replaces the old executable code. Existing remote manifests that include old control profiles are still checked without rewriting their bytes.

## Verification limits

Source and isolated configuration/launcher tests are documented in the v0.6.2 verification report. Verify actual Docker startup, retained records, phone/tablet sign-in, receipt download and remote access on the target host. This change does not claim a host reboot, physical device connection or Gmail delivery was tested.
