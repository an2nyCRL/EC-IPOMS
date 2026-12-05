#!/bin/sh
set -eu
ecipoms_demo_root=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
cd "$ecipoms_demo_root"
. "$ecipoms_demo_root/deploy/owner-demo/common.sh"
ecipoms_demo_name=default
while [ "$#" -gt 0 ]; do
    ecipoms_demo_arg=$1
    case "$ecipoms_demo_arg" in
        --name) [ "$#" -ge 2 ] && [ -n "$2" ] || ecipoms_demo_fail 'Supply a value after --name.'; ecipoms_demo_name=$2; shift 2; continue;;
        --name=*) ecipoms_demo_name=${ecipoms_demo_arg#*=};;
        --help|-h) printf '%s\n' 'Usage: sh stop-owner-demo.sh [--name=class2]' 'Stops only that owner demo. All accounts, database volumes and private profiles are kept.'; exit 0;;
        *) ecipoms_demo_fail "Unknown argument: $ecipoms_demo_arg";;
    esac
    shift
done
ecipoms_demo_identity
ecipoms_demo_read_profile
ecipoms_demo_docker
# A partially initialized demo can also be stopped; no initialization or deletion occurs here.
ecipoms_demo_compose stop app worker db
printf '%s\n' "Stopped $ecipoms_demo_project only. Its accounts, volumes, keys and private profile are preserved."
