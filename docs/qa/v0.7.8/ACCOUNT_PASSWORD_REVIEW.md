# Account and password review — v0.7.8

This records the initial password/account gate. The subsequent Unicode identity and optional-contact correction, its additional checks and the latest account DOM rerun are documented in `ACCOUNT_FIELD_PARITY_REVIEW.md`. Individual result files identify the tested source hashes.

## Implemented behavior

New passwords accept **6–15 characters**, as explicitly required for the classroom system. The same policy applies to first-owner setup, employee email-link completion, invited-owner account creation, password reset and My Account password changes. Policy metadata returned by public account options and email-link inspection also reports 6 and 15.

The core policy remains shared with retained compatibility methods that hash new passwords. Login, current-password confirmation and reauthentication do **not** apply new-password length limits. Existing longer credentials remain valid and existing account hashes are not rewritten by this update.

The implementation continues using Argon2id, the common-password blocklist, existing credential rate limits and single-use email links. Common short passwords were added to the blocklist so that entries such as `123456` and `password` are rejected under the shorter minimum.

## Concrete inconsistencies corrected

| Finding | Change | Evidence |
| --- | --- | --- |
| The core hasher, account helper, policy API and account forms used separate 15–64 rules. | Central 6/15 server constants govern every new hash; account validators and policy responses use them. Account forms use one matching client policy and hint. | PHP and DOM boundary cases across all five creation/change flows. |
| The hasher counted NFC-normalized Unicode while the account helper and browser counted the original text. | Browser and server both normalize to NFC before counting Unicode code points and matching confirmation. | Emoji and decomposed accent cases at 5, 6, 15 and 16 characters. |
| PHP's basic trim and JavaScript trim disagreed on whitespace-only passwords copied from formatted text. | New-password blank detection uses the same Unicode whitespace set on both sides. | Nonbreaking spaces, ideographic spaces and byte-order-mark spaces all receive the same blank-field errors. |
| A 15-unit HTML maxlength would cut off valid emoji or decomposed input. | Password inputs preserve the whole value and validate the normalized length on submission. | DOM verifies no such truncating attribute and exact submitted Unicode values. |
| New-password validation wrapped a missing password-blocklist service error as a user validation mistake. | Only actual 422 policy errors become field errors. A missing blocklist preserves its 503 service status. | PHP service-error regression. |
| Development employee and owner generators created passwords longer than the new ceiling. | Generate random 15-character credentials through the same hasher. | Actual disposable development seed and owner-showcase operations; generated credentials verified against their hashes. |
| Owner invitation dates used the viewer's browser timezone, unlike café records elsewhere in the app. | Format invitation and request dates explicitly in `Asia/Manila`. | DOM invitation-expiry assertion using a UTC timestamp. |

Uniform blank-field errors, matching errors, editable drafts and accessible password visibility buttons remain in place. Revealing one password does not reveal its confirmation. Busy forms still mask the fields and reject duplicate submissions. The existing account stylesheet's reserved error space, 44-pixel reveal controls and structured staff records were inspected; native browser layout verification belongs to the separate visual review.

## Verification

| Suite | Passed | Failed | Method |
| --- | ---: | ---: | --- |
| Dedicated password policy | 12 | 0 | Actual PHP services; native PDO SQLite, Argon2id and intl. |
| Staff account access | 32 | 0 | Actual account services and disposable records. |
| Owner lifecycle | 34 | 0 | Actual owner services, isolated SQLite workers and transaction checks. |
| SMS retirement | 13 | 0 | Email-only account contracts and disabled legacy SMS routes. |
| Owner demonstration profile | 8 | 0 | Isolated profile/configuration and local email-sink workflow. |
| Dedicated password UI | 10 | 0 | Actual account JavaScript module in jsdom; synthetic API. |
| Maintained account UI | 16 | 0 | jsdom form, draft, focus, busy and approval checks. |
| Maintained account recovery UI | 13 | 0 | jsdom expiry, conflict, field and focus checks. |
| Maintained owner UI | 24 | 0 | jsdom owner invitation, access changes and error handling. |
| Maintained email-only UI | 14 | 0 | jsdom checks against stale SMS options. |
| **Total** | **176** | **0** | **99 PHP checks; 77 DOM checks.** |

The dedicated policy suite checks both valid boundaries for all five account flows. Invalid 5-character, 16-character and mismatched inputs leave staff credentials and link-consumption state unchanged. Employee completion still creates a pending employee; email verification alone does not grant operational access. First-owner setup still requires the configured mailbox, and additional owners still require a valid invitation. Retained long passwords are tested for login, current-password proof, reauthentication and existing-employee owner-invitation acceptance.

Reports saved beside this file record the exact tested source hashes. Maintained suites' original result files were restored after copying this release's rerun evidence here, preserving historical release evidence.

No live account, external email, SMS message, deployment or GitHub action was performed in this workstream. DOM checks do not prove rendered browser geometry, screen-reader output, email delivery or production authentication. No MySQL server was used for this account-policy verification.

## Repeat the focused checks

Use the project's normal PHP runtime with `intl`, Argon2id and native PDO SQLite available:

```sh
php tests/password-policy-v078.php
```

For the account module, install or select the existing jsdom test dependency and run:

```sh
ECIPOMS_DOM_MODULES=/absolute/path/to/node_modules node --experimental-vm-modules tests/ui/password-policy-v078.cjs
```

Both focused suites write their results to `docs/qa/v0.7.8/`. These are disposable automated tests; they do not require real employee passwords or outbound email.
