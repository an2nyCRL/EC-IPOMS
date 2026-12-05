# Gmail and automatic email — v0.7.0 Docker installation

Use **[the Gmail section of the complete setup guide](../SETUP_DOCKER_TAILSCALE.md#7-configure-actual-gmail-delivery)**. It contains the exact current file path, SMTP fields, worker recreation command and non-sending check for `ec-ipoms-fresh-063`.

The new installation begins with a private file transport. Configure the sender once in the new `storage/private/worker.env`; employee recipients do not each need an App Password. Preserve that file's newly generated keys, database settings and deployment epoch. Do not overwrite it with the previous installation's full worker file.

The Compose stack runs one mail worker every 60 seconds with batches of up to 20 due messages. No separate Windows scheduled task, manual recurring command or Linux systemd timer is needed for this Docker route.

`mail-check` validates local configuration and does not contact Gmail. `mail-status` reports aggregate queue state without exposing message codes or recipients. Actual delivery is established only after a new registration/verification/reset email arrives in the intended inbox and its flow succeeds.

Failed sends are retried with backoff and expired/consumed messages are discarded. Request a fresh link after correcting a persistent sender problem. Transport acceptance does not guarantee inbox delivery. No Gmail credential, real SMTP login or inbox delivery was tested while preparing this source package.

Google's current guidance: [Sign in with app passwords](https://support.google.com/accounts/answer/185833). App Passwords require 2-Step Verification, may be unavailable under some account policies, and are revoked when the Google account password changes. This release implements authenticated SMTP, not Google OAuth sign-in.

Older non-Docker scheduler examples remain under `deployment/` for other hosting arrangements; they are not used in the current complete setup path.

## Trusted link origin

The automatic LAN/fresh/remote Compose profiles explicitly supply the active `ECIPOMS_MAIL_ORIGIN`. A manually run worker must have the same trusted `APP_ORIGIN` in its private worker configuration or be invoked with `--origin=https://your-real-cafe-address`. New private worker files include the origin; preserve existing outbox keys, database credentials and deployment epoch. Invalid/mismatched origins are rejected instead of sending an attacker-controlled link.

Account links expire after five minutes. Request a fresh link after correcting a sender failure. Verify actual inbox arrival and successful use before treating the setup as complete. `mail-check` is deliberately a non-sending configuration check.
