#!/bin/sh
# Prepare public access for the completed fresh demo; never seed or reset data.
set -eu
ecipoms_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ecipoms_dir"
if [ "${1:-}" = '--help' ] && [ "$#" = 1 ]; then
  printf '%s\n' 'Usage: sh setup-remote.sh' 'Run on the one hosting laptop after fresh setup. A real Tailscale sign-in is required. No credentials are included.'; exit 0
fi
[ "$#" = 0 ] || { printf '%s\n' 'Usage: sh setup-remote.sh' >&2; exit 2; }
. ./deploy/remote/launch-common.sh
ecipoms_host_checks
if [ -e storage/private/remote.prepared.json ] || [ -L storage/private/remote.prepared.json ]; then
  ecipoms_remote_profile
  printf '%s\n' 'Remote configuration already exists. No account, profile, database or tunnel was changed.' 'Use: sh start-remote.sh'
  exit 0
fi
ecipoms_config preflight
ecipoms_tunnel_compose up -d --wait --wait-timeout 90 remote-tunnel
printf '%s\n' 'Sign into your own Tailscale account using the URL printed below. This registers only the dedicated EC-IPOMS tunnel.' 'If sign-in times out, keep this folder and rerun this same setup command after completing the browser sign-in.'
ecipoms_tailscale up --hostname=ec-ipoms-fresh-host --accept-dns=false --timeout=120s
ecipoms_node_json=$(ecipoms_tailscale status --json) || ecipoms_fail 'Could not read the authenticated tunnel identity. No remote profile was created.'
printf '%s\n' "$ecipoms_node_json" | ecipoms_config prepare
ecipoms_remote_profile
ecipoms_saved_tunnel
# Check existing routes before switching the application profile or enabling public access.
ecipoms_check_node
ecipoms_check_route
ecipoms_remote_compose up -d --build --wait --wait-timeout 180
ecipoms_share
