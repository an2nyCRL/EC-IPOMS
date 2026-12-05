# Remote demonstration deployment addendum

This historical addendum describes the remote-access bundle for the v0.5.2 EC-IPOMS application and supplements the earlier SDD's local deployment design. For v0.7.6 setup and upgrade procedures, use [SETUP_DOCKER_TAILSCALE.md](../SETUP_DOCKER_TAILSCALE.md) and [UPDATING_v0.7.6.md](../UPDATING_v0.7.6.md). This note does not establish a current deployed URL or revise the café's operational requirements, invoice registration status or owner-approved business policies.

## One authority for saved data

One host runs the existing PHP application, MySQL database, mail worker and optional POS control services. Browser clients from other networks use the same canonical HTTPS origin. They do not keep independent databases or run another copy of the server. Existing records, accounts, personal PIN hashes and cryptographic keys remain on the host.

This corrected clean edition creates the distinct Compose project `ec-ipoms-clean-demo` and MySQL volume `ec-ipoms-clean-demo_ec_ipoms_mysql`. The earlier `ec-ipoms-fresh-demo` volume remains separate. Once fresh setup is complete, remote activation keeps this new project and volume. The source update does not run SQL migrations or seed commands during remote activation. Existing migration bytes are unchanged.

## Request path

1. The public browser opens the host's real assigned `.ts.net` hostname on HTTPS port443.
2. Tailscale Funnel relays encrypted traffic to the authenticated host node. The dedicated userspace Tailscale container terminates the public TLS connection.
3. Funnel reverse-proxies only to `http://127.0.0.1:9080` within its shared network namespace. Caddy binds only to that loopback address. Docker publishes no remote-origin, database or application host port.
4. Caddy validates Host and the HTTPS marker, then routes normal sales requests to `app` and the restricted `/control`, receipt and authentication routes to `control-web` when controls are enabled.
5. The unchanged application boundary validates the canonical Host, HTTPS proxy, exact POST Origin, session and CSRF token before dispatching operations.

The tunnel uses static backend address `172.30.87.3`; derived application profiles trust only that proxy address. The new address is outside the existing dynamic Docker allocation range `172.30.87.128/25`. The original LAN proxy address `.2` can remain while authentication is first prepared.

## Identity and configuration preservation

Remote setup is CLI-only. It accepts only the completed, explicitly marked fresh teaching installation. A read-only database preflight verifies the matching deployment epoch, existing migration007, exactly the known synthetic owner, a closed business day, no unfinished orders/dining/kitchen work and no pending lifecycle action.

The host must authenticate its own Tailscale account. No provider key/password is included. The helper reads `BackendState`, `Self.DNSName`, `Self.ID` and online status from the actual local CLI output. It rejects invented/invalid hostnames, a changed saved node identity and an unexpected owner configuration.

The helper creates `remote-app.env`, optional `remote-control-app.env`, `remote-compose.env` and a private preparation manifest. Original `.env`, LAN profiles, control profiles/enable marker and worker configuration are retained. Only the reviewed origin, RP hostname, trusted proxy and remote-help fields change in derived profiles. The restricted control worker continues using its original credentials/project.

Gmail sender fields may later be updated in the original worker file without invalidating the prepared remote profiles. Database/epoch/outbox keypair mismatches are still refused. All newly generated private files use0600 on the Linux runtime; the Windows fresh installer also creates a restricted private directory ACL, subject to native host verification.

## Hostname and browser effects

The canonical origin uses the host's assigned HTTPS address, without the old LAN port. `https://the-actual-assigned-hostname.ts.net` is a placeholder; read the real address from the configured host. HTTPS cookies remain Secure, HttpOnly, SameSite Strict and scoped to the host. Existing account and PIN records are retained, but each browser must sign in/enroll at the new origin. Real owner hardware credentials remain RP-bound; the convenient helper therefore refuses a real owner migration.

New saved-receipt QR links already derive from `APP_ORIGIN`, so they use the shared address without changing receipt-generation logic. Previously downloaded content retains its previous link. The connection-help dialog switches from LAN/CA instructions to remote/browser instructions and wraps long hostnames on narrow screens.

## Route ownership, startup and shutdown

The tunnel container's state lives in `ec-ipoms-clean-demo_ec_ipoms_remote_tailscale`, preserving the provider node identity across container recreation. The Tailscale image is pinned to its verified multiarchitecture digest; the index includes Linux arm64 and amd64.

Launchers verify that both the existing database and tunnel state volumes are present before a daily start. They refuse to create empty replacements. They compare the current node against the saved identity and refuse unrelated TCP, website, public-route or path configuration. They never issue a global Funnel reset.

Daily tunnel-only startup uses `--no-recreate`. The subsequent complete Compose model reconciles the tunnel and shared-namespace proxy together. The control runner waits for a healthy app. The original lifecycle admission state is retained; an authenticated Start POS reconciles a deliberate stopped/error state.

The host's `stop-remote` command disables only the reviewed public route and verifies its inactive status before recording a pause. Database, accounts and tunnel identity remain. Tablet POS controls only operate the sales service; the laptop, Docker, database, proxy, receipt service and tunnel must stay running for remote control to work.

## Remote requirements and evidence mapping

| Requirement | Implementation | Verification source |
|---|---|---|
| One remote browser address/shared database | Standalone remote Compose with preserved project/volume identities | `tests/remote-compose.py`, `tests/remote-config.php` |
| No browser-side Docker or VPN requirement | Public Funnel route; standard HTTPS application | Official Funnel documentation; outside-device acceptance remains required |
| Account/data/key preservation | Derived profiles and read-only preflight | `tests/remote-config.php` |
| Owner/RP protection | Teaching-install restriction, unchanged owner/auth checks | `tests/remote-config.php`, `tests/remote-access-ui.php` |
| Refuse unrelated provider routes | Strict actual-node/ServeConfig validation | `tests/remote-config.php`, `tests/remote-launchers.py` |
| No direct origin/database exposure | Loopback-only gateway and no published host ports | `tests/remote-compose.py`, `tests/remote-proxy.py` |
| Correct client IP and HTTPS forwarding | Trusted proxy, provider-overwritten XFF, alias removal | `tests/remote-proxy.py`, pinned provider source review |
| Always-on receipt/control routing | Existing split routes in remote Caddy config | `tests/remote-proxy.py` |
| Windows host scripts | PowerShell fresh/remote wrappers | `tests/fresh-powershell.py`, `tests/remote-launchers.py` |
| Accurate remote connection help | Remote-aware API and dialog | `tests/remote-access-ui.php`, `tests/remote-access-dialog.cjs` |
| Explicit deployment evidence boundary | Separate test manifest and host acceptance procedure | `docs/qa/clean-install-verification.json`, `REMOTE_ACCESS.md` |

The source/fixture tests do not establish a real Docker deployment, provider authentication, public endpoint, native Windows behavior, outside-network access, phone QR/PDF saving or SMTP delivery. Those remain explicit host acceptance checks. The original v0.5.2 test reports are historical and were not rerun in full for this addendum.
