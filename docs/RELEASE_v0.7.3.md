# EC-IPOMS v0.7.3 — owner accounts and a separate presentation demo

This complete release extends v0.7.2 with the rest of the Business Owner account lifecycle. It preserves the café's existing account identities and records.

## New behavior

- **Staff access → Owners** manages current/former owners and invitation status without adding another main navigation item.
- An active owner can invite a new account or an active verified employee. The invited person accepts a five-minute email link and proves their own account credentials.
- Owners can revoke invitations, remove owner access while assigning an employee role, or deactivate an owner account. The last usable active owner remains protected.
- Acceptance and access removal revoke affected sessions and preserve historical staff IDs. Owner access decisions appear in the owner's existing Staff activity report.
- A dedicated localhost presentation setup starts with no accounts, fresh keys and its own database/volumes. The teacher can see the first owner register through the real email-link flow.
- Legacy owner promotion/removal proposal paths cannot bypass the new invitation and last-owner controls; their stored history remains readable.

The prior 3-piece flavor picker, two distinct first flavors per diner, group shortcuts, table visits, kitchen scopes, expiry batches, purchasing, reports, supplied receiving QR and account profile fields are retained.

## Choose the right instructions

| Your goal | Guide |
| --- | --- |
| Update the existing café on your Mac | [Update to v0.7.3](../UPDATING_v0.7.3.md) |
| Show the teacher how the first owner is created | [Isolated owner demonstration](OWNER_DEMO_v0.7.3.md) |
| Add another owner or remove owner access | [Owner account workflow and design](OWNER_ACCOUNTS_v0.7.3.md) |
| Set up a new real installation on an empty host | [Fresh Docker setup](../SETUP_DOCKER_TAILSCALE.md) |
| Review the executed tests and remaining checks | [Verification](VERIFICATION_v0.7.3.md) |

## Existing-installation update

Keep the existing `~/Documents/EC-IPOMS-v0.6.3` folder, private configuration, Docker project `ec-ipoms-fresh-063`, database volume and saved remote address. Extract the complete release separately and follow the guarded `ditto` overlay and updater instructions. A source copy alone does not migrate the database or recreate the app image.

Migration **013_owner_access** adds invitation and retained access-history tables. Existing migration files are unchanged. No user, owner, business record or password is seeded or deleted by the update; the sealed first-owner state stays sealed.

For the teacher demonstration, make the separate demo working copy described in the demo guide. This leaves the extracted release clean for the live update. There is no need to reset the existing café or copy its database into the demo.

## Scope

Multiple owners now share one café installation. Separate organizations and branch-level data isolation are future architecture work. Current owners are trusted peers with full owner authority; this release does not add mandatory login MFA or two-person approval for owner management.

The download contains source, guides and synthetic verification results. It does not contain the running café database, real staff accounts, private configuration or SMTP credentials. Running the release on the Mac and completing the inbox/browser acceptance checks remains a host operation.
