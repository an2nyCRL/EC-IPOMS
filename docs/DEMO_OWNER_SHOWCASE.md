# Generated presentation accounts — v0.6.3

The complete fresh installer creates `demoowner` and two Lead Operator employee accounts. Their passwords and employee PINs are randomly generated on the host and saved in `storage/private/demo-owner-access.json` and `storage/private/demo-access.json` respectively. Read those files privately. No shared default password is included in the ZIP.

Use the current HTTPS address printed by `setup-remote`/`start-remote`. Password sign-in is available immediately; PIN login uses an enrolled staff browser. Invitation and forgotten-password messages reach real inboxes only after the sender is configured as described in [MAIL_SETUP.md](MAIL_SETUP.md).

Both Lead Operator and Business Owner may directly cancel an unpaid pending order with a reason and confirmation. No approval request or hardware ceremony is required for that action. An already resolved historical request opens the saved order details. This does not remove the stronger protections for other sensitive owner actions.

The synthetic owner account is for the requested classroom installation. It is not a registered real owner, does not prove hardware authentication and must not be presented as a completed production-owner handover. Real owner enrollment remains a separate protected process.

Use [the complete guide](../SETUP_DOCKER_TAILSCALE.md) for setup. Do not overlay an old owner add-on or rerun seed commands on an existing database.
