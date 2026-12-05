# Business Owner accounts in EC-IPOMS v0.7.3

EC-IPOMS now supports several individual Business Owner accounts for the **same café installation**. One account is created during installation; later owners join by invitation and accept using their own email account. Each owner has their own sign-in and recorded actions.

An owner account is an application permission. It does not establish legal ownership of the business. The current release has one shared café database and operating context, not separate companies or branch-specific data partitions.

## First owner: the trust starting point

1. The person configuring the installation supplies the intended owner's email address locally.
2. Before first-owner setup is complete, the homepage offers **Set up Business Owner**.
3. Enter a full name, username and the configured owner's email address. The application sends a five-minute, single-use email link to that mailbox.
4. The recipient opens the link, chooses and confirms their own password, and submits the form.
5. The account becomes active and first-owner setup is sealed. Later public requests cannot create another owner.

Opening an email link does not itself claim ownership. The final form must be submitted through the normal session, origin and CSRF checks. The configured mailbox and the host administrator are the initial trust boundary; public visitors cannot choose an arbitrary email address to become the first owner.

Updating an installation preserves this sealed state. Deactivating an account never reopens first-owner registration. For a presentation, create an isolated demo as described in [the owner demo guide](OWNER_DEMO_v0.7.3.md).

## Add another owner

Sign in as a Business Owner and open **Staff access → Owners**. Enter the recipient's email address and a short reason for granting full owner access. If the last password confirmation is no longer fresh, confirm your password, review the retained form and submit again.

The recipient must open the invitation email within five minutes:

| Recipient | What acceptance requires | Result |
| --- | --- | --- |
| New email address | Full name, available username, password and matching confirmation | A new, verified owner identity is created |
| Active, verified employee | Their current account password | Their existing identity becomes an owner; their username, password and historical actions remain |
| Pending, inactive, quarantined or already-owner account | Invitation is refused | Review the account through the appropriate existing workflow first |

An employee cannot choose the Owner role during self-registration or through the employee role selector. Receiving an invitation is also insufficient by itself: the recipient must complete acceptance. An existing employee must prove their current password in addition to holding the email link.

Resending issues a new invitation link and invalidates the previous one. A pending invitation can be revoked. Expired or invalidated links require a new invitation from an active owner; the public first-owner setup is not a recovery shortcut.

An invitation also stops working if the authorizing owner's access changes, or if the invited employee's bound account access changes. The mail worker rechecks authorization before sending a queued invitation. No email delivery is claimed merely because the request was queued.

## Remove owner access or deactivate an owner

Open the owner's entry under **Staff access → Owners** and choose the appropriate action:

| Action | Use it when | Result |
| --- | --- | --- |
| Change to employee | The person will continue as an employee | Removes owner access. Choose Lead Operator, Cashier, Kitchen Staff, Inventory Staff or Inventory Viewer. Existing active status is retained. |
| Deactivate account | The person should no longer sign in | Sign-in access is disabled; the owner designation is retained as historical account information. |
| Revoke invitation | The person has not accepted yet | The pending invitation becomes unusable; no owner account is granted. |

Provide a reason and confirm your password when requested. The server checks the displayed record version so a stale form cannot silently overwrite a newer access decision.

**At least one other usable, active, verified owner must remain before removing a current owner's access.** A disabled, unverified, quarantined or incomplete account does not satisfy this safeguard. The ownership changes share a database lock so concurrent requests use the same last-owner check.

You can step down or deactivate your own account only when another usable active owner remains. Doing so signs you out. Any affected account's existing sessions and related credentials are revoked; it must sign in again if it retains an active employee role.

An inactive owner can have their owner designation removed without being reactivated. Employee reactivation is a separate deliberate action in Staff access. To restore that person as an owner later, change them to an employee, reactivate the employee account, then issue a new owner invitation for them to accept. There is no one-click “restore owner” bypass.

## History and reports

No owner identity is physically deleted through this workflow. Orders, payments and audit events continue to refer to the same staff ID. A former owner remains visible in owner access history and in employee management when assigned an employee role.

The existing **Staff activity** report includes first-owner setup, owner invitations, invitation revocation, acceptance, removal/deactivation and employee access decisions when generated by a Business Owner. It records the executor, time, affected record, reason and relevant role changes. The acceptance event identifies the recipient as the executor and preserves the inviting owner's staff ID.

Lead Operators retain operational activity reporting; owner and employee access decisions are excluded from their report. Account secrets, invitation tokens and private contact fields are excluded from exported report data. There is no redundant separate owner report.

## Security properties and limits

The implementation follows the principles of checking authorization on every request, restricting access to the role that needs it, and reauthenticating sensitive account changes. See the [OWASP Authorization Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html) and [Authentication Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html).

Deployments with separate restricted database principals must apply the v0.7.3 grant additions described in the [update guide](../UPDATING_v0.7.3.md#separately-restricted-database-accounts). The migration creates the tables; a database administrator must separately authorize the application and worker to use them.

Invitation links use cryptographically random tokens, a stored digest, expiration and single-use consumption in the same transaction as the owner grant. Applying these properties to invitations follows the same token-handling principles described by the [OWASP Forgot Password Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html). The five-minute duration is this project's policy, not an assertion that OWASP mandates exactly five minutes.

All current owners are equally trusted administrators of this café. A current owner can invite another owner or remove another owner's access while preserving at least one usable owner. The last-owner safeguard prevents accidental lockout; it is not independent approval by a second person. Email verification does not constitute mandatory multi-factor authentication at every login.

For a larger organization, useful next steps are mandatory owner MFA, independent approval for selected high-risk ownership changes, a reviewed emergency recovery procedure, and separate organization/location membership. These are future controls, not features claimed by this release.

## What scalability means here

| Growth need | v0.7.3 status |
| --- | --- |
| Two or more owners of the same café, each accountable for their own actions | Implemented |
| Additional cashier, kitchen, inventory and lead accounts with limited responsibilities | Implemented through existing staff roles |
| Demonstrating first-owner setup without resetting an existing installation | Implemented through the separate demo |
| Separate businesses with isolated records on one hosted platform | Requires a tenant/organization membership model and systematic data isolation |
| Several branches with branch-specific stock, tills, transfers and reporting | Requires location-scoped records, permissions and workflows |
| A primary legal/billing owner distinct from multiple full-access administrators | A product policy decision for a future commercial version |

Commercial systems do not all use the word “owner” in the same way. For example, [Shopify's managed roles](https://help.shopify.com/en/manual/your-account/users/roles/roles-managed-by-shopify) distinguish the single store/organization owner from administrative roles assignable to multiple users. EC-IPOMS uses **Business Owner** for the café's trusted co-administrators. The label should not be mistaken for a verified legal ownership record.

If the project later hosts several businesses, introduce organizations and memberships explicitly. If one business opens several branches, give operational records a location and scope each membership's permissions to its locations. Adding a `business_id` to one table or another Owner option to a dropdown would not by itself establish safe multi-business isolation.

## Verification

See [v0.7.3 verification](VERIFICATION_v0.7.3.md) for the checks actually run, source hashes and remaining host acceptance. Native PDO SQLite tests and DOM tests do not prove real MySQL concurrency, browser rendering, inbox delivery or target Docker operation.
