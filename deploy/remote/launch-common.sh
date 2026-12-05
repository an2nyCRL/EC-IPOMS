# Sourced by the host-side remote launchers. Never source private .env files.
ecipoms_project='ec-ipoms-fresh-063'
ecipoms_target='http://127.0.0.1:9080'
ecipoms_socket='/var/run/tailscale/tailscaled.sock'

ecipoms_fail() { printf '%s\n' "$*" >&2; exit 1; }
ecipoms_regular() {
  [ -f "$1" ] && [ ! -L "$1" ] || ecipoms_fail "Missing or linked file: $1. Preserve the installation and review REMOTE_ACCESS.md."
}
ecipoms_host_checks() {
  [ ! -L storage ] && [ ! -L storage/private ] || ecipoms_fail 'Linked private storage is not accepted.'
  for ecipoms_path in storage/private/fresh-install.complete storage/private/fresh-install.started deploy/remote/configure.php deploy/remote/tunnel-bootstrap.yaml compose.remote.yaml deploy/fresh/bootstrap.yaml; do ecipoms_regular "$ecipoms_path"; done
  [ "$(cat storage/private/fresh-install.complete)" = "$ecipoms_project" ] || ecipoms_fail 'This is not the completed fresh demonstration installation. Nothing was reset.'
  command -v docker >/dev/null 2>&1 || ecipoms_fail 'Open Docker Desktop on the hosting laptop first.'
  docker info >/dev/null 2>&1 || ecipoms_fail 'Docker is not running. Open Docker Desktop on the hosting laptop.'
  docker compose version >/dev/null
  docker volume inspect "${ecipoms_project}_ec_ipoms_mysql" >/dev/null 2>&1 || ecipoms_fail 'The saved database volume is missing. Stopped to avoid creating an empty replacement.'
}
ecipoms_config() {
  docker compose -p "$ecipoms_project" -f deploy/fresh/bootstrap.yaml run --rm --no-deps -T --user "$(id -u):$(id -g)" setup php deploy/remote/configure.php "$@"
}
ecipoms_tunnel_compose() {
  docker compose -p "$ecipoms_project" -f deploy/remote/tunnel-bootstrap.yaml "$@"
}
ecipoms_tailscale() {
  ecipoms_tunnel_compose exec -T remote-tunnel tailscale --socket="$ecipoms_socket" "$@"
}
ecipoms_remote_profile() {
  ecipoms_regular storage/private/remote-compose.env
  ecipoms_regular storage/private/remote-app.env
  ecipoms_regular storage/private/remote.prepared.json
  ecipoms_config validate >/dev/null
  ecipoms_remote_host=$(sed -n 's/^ECIPOMS_REMOTE_HOST=//p' storage/private/remote-compose.env)
  [ -n "$ecipoms_remote_host" ] || ecipoms_fail 'The saved remote address is missing.'
  ecipoms_remote_url="https://${ecipoms_remote_host}"
}
ecipoms_remote_compose() {
  ECIPOMS_REMOTE_HOST="$ecipoms_remote_host" docker compose -p "$ecipoms_project" --env-file storage/private/remote-compose.env -f compose.remote.yaml "$@"
}
ecipoms_saved_tunnel() {
  docker volume inspect "${ecipoms_project}_ec_ipoms_remote_tailscale" >/dev/null 2>&1 || ecipoms_fail 'The saved Tailscale state volume is missing. Stopped to avoid creating a different remote identity.'
}
ecipoms_check_node() {
  ecipoms_node_json=$(ecipoms_tailscale status --json) || ecipoms_fail 'The tunnel is not signed in or ready. Preserve its state; run setup-remote.sh if initial sign-in was interrupted.'
  printf '%s\n' "$ecipoms_node_json" | ecipoms_config check-node >/dev/null
}
ecipoms_check_route() {
  ecipoms_route_json=$(ecipoms_tailscale funnel status --json) || ecipoms_fail 'Could not inspect the saved Funnel route. No route was changed.'
  printf '%s\n' "$ecipoms_route_json" | ecipoms_config check-route >/dev/null
}
ecipoms_share() {
  ecipoms_check_node
  ecipoms_check_route
  printf '%s\n' 'Enabling this EC-IPOMS public HTTPS route. If Tailscale prints an approval link, open it in your browser and approve Funnel, then run start-remote.sh again.'
  ecipoms_tailscale funnel --bg --https=443 "$ecipoms_target"
  ecipoms_route_json=$(ecipoms_tailscale funnel status --json) || ecipoms_fail 'Could not verify the provider route status. Check it before claiming remote access.'
  printf '%s\n' "$ecipoms_route_json" | ecipoms_config mark-active
  printf '\nShared EC-IPOMS address: %s\n' "$ecipoms_remote_url"
  printf '%s\n' 'Funnel reports this route enabled. Ask a classmate on another internet connection to open it and sign in.' 'Clients only need a browser. Keep this hosting laptop, Docker and internet running.'
}
