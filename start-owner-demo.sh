#!/bin/sh
set -eu
ecipoms_demo_root=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
cd "$ecipoms_demo_root"
. "$ecipoms_demo_root/deploy/owner-demo/common.sh"
ecipoms_demo_name=default
ecipoms_demo_mode=start
while [ "$#" -gt 0 ]; do
    ecipoms_demo_arg=$1
    case "$ecipoms_demo_arg" in
        --name) [ "$#" -ge 2 ] && [ -n "$2" ] || ecipoms_demo_fail 'Supply a value after --name.'; ecipoms_demo_name=$2; shift 2; continue;;
        --name=*) ecipoms_demo_name=${ecipoms_demo_arg#*=};;
        --status) ecipoms_demo_mode=status;;
        --mail-status) ecipoms_demo_mode=mail-status;;
        --help|-h) printf '%s\n' 'Usage: sh start-owner-demo.sh [--name=class2] [--status|--mail-status]' 'Resumes this demo only. It never recreates a missing database volume or resets an owner.'; exit 0;;
        *) ecipoms_demo_fail "Unknown argument: $ecipoms_demo_arg";;
    esac
    shift
done
ecipoms_demo_identity
ecipoms_demo_read_profile
[ -f "$ecipoms_demo_profile/initialized" ] && [ ! -L "$ecipoms_demo_profile/initialized" ] && [ "$(cat "$ecipoms_demo_profile/initialized")" = "$ecipoms_demo_project" ] || ecipoms_demo_fail 'This demo did not finish initialization. Preserve it and use a new --name for another setup; no replacement database will be created.'
ecipoms_demo_docker
ecipoms_demo_verify_image
ecipoms_demo_verify_config
ecipoms_demo_owned_resources
case "$ecipoms_demo_mode" in
    status) ecipoms_demo_compose ps; exit 0;;
    mail-status) ecipoms_demo_compose run --rm --no-deps -T tools bin/console.php mail-status --worker=/run/ecipoms/demo/worker.env; exit 0;;
esac
ecipoms_demo_compose up -d --wait --wait-timeout 180 app worker
printf '%s\n' "Owner demo: http://localhost:$ecipoms_demo_port" "Project: $ecipoms_demo_project" 'Use a dedicated private browser window on this Mac. Existing demo accounts are preserved.'
