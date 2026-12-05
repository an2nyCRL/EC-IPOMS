#!/bin/sh
# Stop only this public Funnel route. Leave the app, data and Docker running.
set -eu
ecipoms_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ecipoms_dir"
if [ "${1:-}" = '--help' ] && [ "$#" = 1 ]; then printf '%s\n' 'Usage: sh stop-remote.sh' 'Disables only the reviewed EC-IPOMS public route; does not stop or erase the database.'; exit 0; fi
[ "$#" = 0 ] || { printf '%s\n' 'Usage: sh stop-remote.sh' >&2; exit 2; }
. ./deploy/remote/launch-common.sh
ecipoms_host_checks
ecipoms_remote_profile
ecipoms_saved_tunnel
ecipoms_check_node
ecipoms_check_route
ecipoms_tailscale funnel --bg --https=443 "$ecipoms_target" off
ecipoms_route_json=$(ecipoms_tailscale funnel status --json) || ecipoms_fail 'Could not read the final route status. Do not assume public access stopped.'
printf '%s\n' "$ecipoms_route_json" | ecipoms_config mark-paused
printf '%s\n' 'The EC-IPOMS public route is paused. Database, accounts, saved profiles and tunnel identity were retained.' 'To share it again: sh start-remote.sh'
