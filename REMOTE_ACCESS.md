> v0.7.2: follow [README.md](README.md), [the current setup guide](SETUP_DOCKER_TAILSCALE.md), or [the update guide](UPDATING_v0.7.2.md). The retained material below describes an earlier release and is not the current account-creation procedure.

# Shared access — v0.6.3

Follow **[SETUP_DOCKER_TAILSCALE.md](SETUP_DOCKER_TAILSCALE.md)**. The complete route is `setup-fresh`, then `setup-remote`, then the actual printed HTTPS address. Everyday startup uses `start-remote`.

Tailscale runs inside Docker on the host. Browser users do not need a Tailscale client. The public address is assigned to the authenticated device and its saved state; no URL is activated merely by extracting the ZIP. The host must stay awake, online and running Docker.

The new project is `ec-ipoms-fresh-063` and its requested device name is `ec-ipoms-fresh-host`. Keep its generated private configuration and named volumes. Use the current guide's exact commands for Gmail and daily shutdown.
