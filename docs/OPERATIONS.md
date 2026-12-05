> Current v0.7.2: see [the feature guide](RELEASE_v0.7.2.md), [update instructions](../UPDATING_v0.7.2.md) and [verification](VERIFICATION_v0.7.2.md). The older material below is historical context, not the current account or installation workflow.

# Operations and deployment checks — v0.5.0

Use `UPGRADE_0.5.0.md` for an existing installation and `MAIL_SETUP.md` for the actual private worker settings and automatic schedule. Current local evidence is in `qa/v0.5.0-verification.json`.

## Development is not deployment

The base compose.yaml publishes only a loopback development port and contains clearly named development database passwords. It is not a production configuration. The PHP built-in server, writable source volume, shared development DB account, local mail sink and FFI test extension must not be carried into live service.

The delivered lockfile was installed and checked locally. A production deployment still needs a reviewed release/lockfile; Apache or equivalent HTTPS server; a stable, exact origin and WebAuthn RP ID; synchronized time; reviewed fiscal settings; two real owner custodians; least-privilege DB/OS principals; and independently retained recovery evidence. Use `deployment/apache-example.conf` and `deployment/privileges.example.sql` as starting points, replacing every placeholder. Test their actual permissions.

## Application and worker jobs

The application account may read its protected app configuration but must not modify source code. Serve only `public/`. Protect sessions and private data using OS ACLs. Keep worker credentials and backup decryption keys outside the web application's read access. Disable production display_errors and retain sanitized error references in a private log. No raw request body, password, email code or key is logged intentionally.

Set `ECIPOMS_CONFIG` to the private application config path for the web runtime and relevant CLI processes. Do not trust arbitrary reverse-proxy headers; only explicitly configured proxy IPs may supply HTTPS termination proof.

Schedule under appropriate separate identities:

```sh
# Every minute; sender credentials only available to the mail worker.
php bin/console.php mail-worker --worker=/private/worker.env --limit=20
# Every minute; stale stored states are swept, while requests still check deadlines.
php bin/console.php expire --config=/private/app.env
# On a recorded cadence and after security incidents.
php bin/console.php audit-check --config=/private/audit-app.env
php bin/console.php audit-export --config=/private/audit-app.env --ops=/private/archive.env
```

A checkpoint gap must trigger investigation. A hash chain on the same compromised host is not independently tamper-proof. Directory archives must be copied to a separately administered store; S3 mode requires Object Lock/versioning and reviewed restricted IAM credentials. The tool requests COMPLIANCE retention and requires a returned version ID, but the actual bucket policy and retained object must still be verified independently.

## Backup creation

Install a matching MySQL 8 client on the operations host. The application development image does not bundle a tested `mysqldump` workflow. A full target-host dump/import drill remains unverified. The backup account needs the reviewed read-only dump privileges; there is no need to give the runtime a root password.

A private MySQL defaults file contains the real connection parameters:

```ini
[client]
host=127.0.0.1
user=ACTUAL_BACKUP_USER
password=ACTUAL_PRIVATE_PASSWORD
```

Set `MYSQL_DEFAULTS_FILE`, `MYSQL_DATABASE` and optionally `MYSQLDUMP_BINARY` in a separate operations env file. Do not place secrets in process command arguments or Git.

```sh
php bin/console.php backup --config=/private/backup-app.env --ops=/private/backup.env --output=/private/new-name.ecb
```

The tool reads a transaction-consistent dump stream, encrypts it with authenticated secretstream and seals the stream key to the owner backup public key. Its encrypted manifest contains application keys needed to decrypt stored data. It refuses to overwrite files and does not mark a partial/failed dump complete. Copy successful output and its digest to independent retention-protected and offline custody. No unencrypted SQL file is intentionally written by this command.

## Restore drill / incident recovery

1. Stop financial writes and preserve incident evidence. Record the newest independent checkpoint, factor revocations and release manifest.
2. Use a clean, reviewed machine and new empty database, not the suspected host or live database. Obtain both owners' independent identity/evidence packages and required key custody. Do not ask a developer to invent an owner password.
3. Authenticate/decrypt a selected backup with the owner-only key file:

```sh
php bin/console.php backup-extract --owner=/offline/backup-owner.env --input=/archive/selected.ecb --directory=/private/new-restoration
```

4. Inspect the returned manifest privately. Import the authenticated SQL using the separate migration/restore principal into the new empty target. **The extraction tool deliberately does not perform this import or activate the restored accounts.** Never execute a backup merely because its filename looks right; authenticity verifies its origin, not every application's SQL safety property.
5. Compare restored invoices, ledger, balances, audit head and exact timestamps with independently retained checkpoints. Reconcile later payments, refunds, held outcomes and credential revocations. Do not silently claim a backup contains events after its snapshot.
6. Preserve keys required for historical ciphertext. Generate a new deployment epoch and replace it in the reviewed app/worker configuration and restored system state through a controlled migration. Revoke all old authentication sessions, email grants/challenges, obsolete pending WebAuthn challenges and stale approvals. Reapply post-backup account/factor revocations from independent evidence. Do not run `keys` over restored ciphertext.
7. Rotate compromised secrets with a separately reviewed re-encryption/re-digest migration where necessary. There is no automatic all-keys-lost ownership-reset command. Surviving factors/spares, independent ownership evidence and custody verification govern narrow re-enrollment on the clean host. If all evidence is missing/disputed, retain the data and use business/legal ownership resolution rather than a backdoor.
8. Verify real owner access, pending service/financial state, SMTP and a sample invoice reprint. Record recovery time and recovered point, obtain independent owner release approval, then reconnect the clean installation.

A complete MySQL restore and post-backup revocation drill is mandatory before production. The included synthetic dump round-trip test does not replace it.

## Required release evidence

| Gate | Evidence to retain |
|---|---|
| Source/dependencies | Exact commit/build digest, reviewed lockfile, clean dependency audit, non-author review and rollback artifact |
| MySQL | The isolated MySQL 8.4.13 migration/privilege/concurrency checks passed; validate the actual target account, configuration, backup and restore, as described in TESTING.md |
| Identity | Both owner devices plus spare keys, exact origin/RP, ordinary invitation/password/PIN/recovery and old-address change notification tests |
| Email | Business-controlled eligible Gmail/SMTP sender, successful inbox-delivery checks and automatic-worker restart evidence, expired/refused/failed queue tests |
| Fiscal/payment | Actual business profile, verified applicable invoice/discount treatment, authorized rates, merchant receipt/refund procedure |
| Operations | Target hardware load, local HTTPS trust, printer layout, physical access, clean restore drill and independent retained checkpoints |
| Data protection | No demo accounts/keys, private file ACLs, tested logs/backups, approved retention schedule and de-identification procedures |

Only after those gates set the private `PRODUCTION_RELEASE_ENABLED=1`, verify `doctor`, and allow business writes. This flag is a release control, not a certificate or proof that the gates happened.

## v0.5 phone/tablet and invoice handoff

DEPLOYMENT_LAN.md describes the separate Apache/Caddy HTTPS stack, private database network and automatic mail worker. It is prepared source/configuration, not evidence of a target-host Docker deployment. BILLING_AND_DISCOUNTS.md covers owner invoice settings, statutory calculations, identity-evidence limits, PDF copies and withheld-tax exclusions. Follow RELEASE_VERIFICATION.md for the current executed evidence and remaining deployment checks.
