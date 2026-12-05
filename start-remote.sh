#!/bin/sh
# Start the existing shared installation; preserve database and tunnel identity.
set -eu
ecipoms_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ecipoms_dir"
case "${1:-}" in ''|--build|--status) ;; --help) printf '%s\n' 'Usage: sh start-remote.sh [--build|--status]'; exit 0 ;; *) printf '%s\n' 'Usage: sh start-remote.sh [--build|--status]' >&2; exit 2 ;; esac
[ "$#" -le 1 ] || { printf '%s\n' 'Choose only one startup option.' >&2; exit 2; }
ecipoms_mode=${1:-}
. ./deploy/remote/launch-common.sh
ecipoms_host_checks
ecipoms_remote_profile
ecipoms_saved_tunnel
if [ "$ecipoms_mode" = '--status' ]; then
  ecipoms_remote_compose ps
  ecipoms_check_node
  ecipoms_check_route
  printf '%s\n' "$ecipoms_route_json"
  printf 'Configured shared address: %s\n' "$ecipoms_remote_url"
  printf '%s\n' 'Status is read-only. A configured address does not prove public internet reachability.'
  exit 0
fi
# Starting only the saved tunnel makes its identity and route review possible
# before changing the application containers. No new state volume may be made.
# Only the full model may replace this network-namespace owner together with
# its dependent proxy; this reduced bootstrap model must retain it.
ecipoms_tunnel_compose up -d --no-build --no-recreate --wait --wait-timeout 90 remote-tunnel
ecipoms_check_node
ecipoms_check_route
if [ "$ecipoms_mode" = '--build' ]; then
  ecipoms_remote_compose up -d --build --wait --wait-timeout 180
else
  ecipoms_remote_compose up -d --no-build --wait --wait-timeout 180
fi
ecipoms_share
