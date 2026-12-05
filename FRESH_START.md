# Fresh installation — v0.7.2

The current complete instructions are in **[SETUP_DOCKER_TAILSCALE.md](SETUP_DOCKER_TAILSCALE.md)**. Use a new folder and the `ec-ipoms-fresh-063` project. Use [UPDATING_v0.7.2.md](UPDATING_v0.7.2.md) for an existing installation; do not reinitialize it.

## Certificate export recovery

If local startup succeeded but the final public certificate export was unavailable, retain the original error, folder and database. The following retries only the public certificate copy:

```sh
docker compose -p ec-ipoms-fresh-063 --env-file storage/private/lan-compose.env -f compose.fresh.yaml cp proxy:/data/caddy/pki/authorities/local/root.crt ./ecipoms-local-ca.crt
```

This is not a database initialization or completion repair. If `fresh-install.complete` is absent, preserve the original state for review. Do not create a completion marker manually, regenerate keys or reseed the database.
