# EC-IPOMS v0.7.5 — SMS verification and recovery

This release adds optional Philippine SMS verification through Semaphore while preserving the existing café installation, owner accounts, staff roles and v0.7.4 interface. **SMS is disabled until the business supplies its own provider credentials, approved sender and credits.**

## Account changes

| Flow | v0.7.5 behavior |
| --- | --- |
| Employee or first-owner registration | When SMS is enabled, verify the applicant's mobile number first, then complete the five-minute email link and choose a password. SMS-backed email completion must use the same browser profile and session that verified the phone. Employees still need owner approval. |
| New invited Business Owner | Accept the authorized email invitation, choose the new identity/password, and verify a phone in the same browser session when SMS is required. The invitation must remain valid. |
| Existing employee invited to become an owner | Accept the authorized email link using the existing account's current password. Identity, password and history are retained; this promotion does not add a new phone prerequisite. |
| Forgot password | Email links remain available. SMS recovery is an alternative for an eligible account with a previously verified recovery number; the request uses its username or email, not an arbitrary replacement number. |
| My account | **Recovery mobile number** adds or replaces the verified SMS destination using the current password and a code sent to the new number. Completion signs out existing sessions and queues a security notice. Ordinary contact and emergency numbers remain separate. |

Codes contain six digits, expire after five minutes and are single use. Resend has a one-minute cooldown; additional request limits and a shared incorrect-code budget remain in force across resends. A public request response or countdown does not prove that an SMS was queued or delivered. Public responses avoid disclosing account eligibility, phone/account associations or private attempt counts.

Phone proof, email verification and business permissions remain distinct. A verified number does not grant a role, approve an employee or prove legal business ownership. Existing account contact numbers are not silently converted into trusted recovery numbers.

## Delivery and deployment

The new `014_sms_verification` migration stores verified recovery numbers, verification state, abuse counters and an encrypted delivery queue. Public request handlers queue eligible work; a separate SMS worker dispatches it. The transport uses a fixed HTTPS provider endpoint, verifies TLS, caps response size and duration, sanitizes failures, and does not automatically replay an uncertain send. Provider acceptance is not handset-delivery confirmation.

Provider settings belong only in **`storage/private/sms/provider.env`**. The new `setup-sms.sh` and `setup-sms.ps1` helpers create disabled settings without replacing an existing file. Keep `.env`, the saved remote/LAN application profiles, origins and SMTP credentials intact.

The fresh, remote and LAN Compose profiles include the SMS worker. Their dedicated SMS mounts are read-only and refuse automatic host-directory creation. The Apache entrypoint makes a private runtime copy readable by the application. Upgraders stop SMS alongside the other writers before backup/migration, then restart the updated services using the saved project and profiles.

Follow [the v0.7.5 update procedure](../UPDATING_v0.7.5.md) before activating SMS. It keeps the existing **`~/Documents/EC-IPOMS-v0.6.3`** folder and **`ec-ipoms-fresh-063`** project, backs up source/configuration and the database, and applies additive migrations. Then follow [SMS and owner setup](SMS_AND_OWNER_SETUP_v0.7.5.md) to enter provider details locally, recreate app/worker services, and run the read-only `sms-check`. That check does not contact the provider or send a text.

## Business Owner lifecycle

The homepage's **Set up Business Owner account** action is limited to an unclaimed installation and its installer-selected mailbox. Updating or deactivating an account does not reopen it.

An existing owner adds another through **Staff access → Owners → Invite owner**. Removing access uses **Change to employee** or **Deactivate account**, with a reason and recent password confirmation. Another usable active owner must remain. Accounts are retained so orders, payments and audit history keep the original staff identity; there is no physical Delete owner action.

All owners are trusted co-administrators of one café installation. The last-owner safeguard is not independent approval by another person. Registration SMS is not mandatory MFA at every sign-in. Use the [separate owner demo](OWNER_DEMO_v0.7.3.md) to repeat first-owner creation for the teacher; its normal email-only setup does not inherit the live café's SMS credentials or worker.

## Verification and remaining limits

See [v0.7.5 verification](VERIFICATION_v0.7.5.md) for the fresh results, exact commands and test scope. The release checks distinguish native application tests, mocked delivery, DOM execution, source review and daemonless Compose validation.

Real provider approval, credits, handset delivery, inbox delivery, Docker startup on the café host, native Windows behavior, browser/device rendering and native MySQL concurrency require target-environment checks. This release was not deployed to the live café, and no real owner account or provider account was created by these checks.

SMS remains vulnerable to SIM-swap and interception; email recovery remains available. Mandatory phishing-resistant owner MFA, independent approval for sensitive owner changes, and separate branch/company data isolation are not claimed by this release. The existing POS, inventory, reporting, Unli portion rules and supplied GCash image remain in place.
