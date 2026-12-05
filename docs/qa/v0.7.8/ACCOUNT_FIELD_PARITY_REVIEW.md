# Account field parity follow-up — v0.7.8

## Reproduced defects and correction

The account forms and their services disagreed on human text limits. For example, a 51-character accented name fit a field advertised as accepting 100 characters but was rejected because the server counted its 102 UTF-8 bytes. The same issue affected employee registration, first-owner setup, invited-owner creation, profile names, emergency-contact names and relationships. Owner-action reasons had the same byte-versus-character mismatch.

A separate profile defect affected pasted contact numbers: the browser checked a trimmed value but sent the original value. A trailing nonbreaking space therefore passed the browser's phone check and failed the service's ASCII-space trim and phone-format check.

The new account-only `AccountText` helper normalizes human text to NFC, trims the same Unicode whitespace as the browser and enforces actual character limits. The limits remain 100 for names, 60 for relationships, 30 for formatted phone numbers and 255 for owner-action reasons. Phone values still require 7–15 digits and the supported punctuation. Username, email, role and password security rules remain separate from human-text validation.

Account forms perform matching character validation before submitting, retain overlong drafts with an inline error, and send normalized/trimmed contact values. Human text fields avoid a UTF-16 maxlength that would truncate valid supplementary Unicode characters. The shared `Input::text` contract for operational modules was not changed. No database migration is needed: the existing name columns already declare `VARCHAR(100)`.

## Evidence

Before-correction service observations are in `auth-field-parity-before.json`; matching DOM observations are in `auth-field-dom-parity-before.json`. Those records contain lengths, generic errors and submission booleans, without printing passwords, tokens or private contact values.

The follow-up passes **8 PHP checks and 8 new DOM checks**. Its meaningful boundaries include:

- 100-character accented, decomposed and supplementary-character names accepted; 101 rejected.
- Employee, first-owner and invited-owner identity rules preserved, including pending employee access and installer-selected owner email.
- Emergency names and relationships validated at their own limits; blank optional Unicode fields remain optional.
- Pasted Unicode edge spaces removed from contact numbers before validation and storage.
- Private contacts remain encrypted and absent from audit payloads; other staff cannot read them.
- Owner reasons accept 255 characters and reject 256 without consuming invitations or losing acknowledgment.
- Expired/replaced links, changed owner authorization and stale profile versions retain their safeguards.
- Expired-link recovery keeps escaped identity drafts and clears password fields before another link is requested.

After these changes, the existing 67 account UI regressions and the 10 password UI regressions were rerun successfully. Together with the 8 new DOM checks, the latest account DOM gate is **85 passed, 0 failed**. These tests execute the actual module in jsdom and do not establish native-browser geometry or production authentication.

Files:

- `account-fields-results.json` — actual PHP service checks.
- `account-fields-ui-results.json` — new jsdom checks.
- `account-fields-summary.json` — latest source hashes and account DOM totals.

The original 17-command Composer test list also passed **291 checks, 0 failures** after the password change and before this field-parity follow-up. Its exact command snapshot, source hashes, fresh logs and copied artifacts are in `overall-composer-gate/summary.json`. Original historical result JSON files were restored after capture. That earlier gate is distinct from the final release integration run, which includes newly registered v0.7.8 suites.

## Repeat the new checks

```sh
php tests/account-fields-v078.php
ECIPOMS_DOM_MODULES=/absolute/path/to/node_modules node --experimental-vm-modules tests/ui/account-fields-v078.cjs
```

These checks use disposable synthetic records and do not require production credentials or outbound email.
