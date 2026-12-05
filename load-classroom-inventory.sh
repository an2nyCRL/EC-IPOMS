#!/bin/sh
# Explicit sample-data loading into one already running classroom installation.
set -eu
ecipoms_inventory_root=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
cd "$ecipoms_inventory_root"
ecipoms_inventory_fail() { printf '%s\n' "$*" >&2; exit 1; }
ecipoms_inventory_help() {
    printf '%s\n' \
      'Usage: sh load-classroom-inventory.sh --owner-username USER --confirm-demo [--owner-demo [--name NAME]]' \
      'Default: the existing ec-ipoms-fresh-063 classroom installation, including its saved remote profile.' \
      '--owner-demo: use only the selected separate owner demo (default name: default).' \
      'Create the owner through the application first. This command creates no accounts.' \
      'Adds clearly labeled fictional inventory and purchasing records, which appear in reports.' \
      'A repeat run preserves all prior samples and teacher edits. It never refills or resets them.' \
      'No services are started, rebuilt, stopped, or reset. Read docs/TEACHER_WALKTHROUGH_v0.7.9.md.'
}
ecipoms_inventory_owner=
ecipoms_inventory_owner_seen=0
ecipoms_inventory_confirm=0
ecipoms_inventory_demo=0
ecipoms_inventory_name=default
ecipoms_inventory_name_seen=0
while [ "$#" -gt 0 ]; do
    ecipoms_inventory_arg=$1
    case "$ecipoms_inventory_arg" in
        --owner-username|--owner-username=*)
            [ "$ecipoms_inventory_owner_seen" -eq 0 ] || ecipoms_inventory_fail 'Supply --owner-username only once.'
            ecipoms_inventory_owner_seen=1
            case "$ecipoms_inventory_arg" in
                --owner-username) [ "$#" -ge 2 ] || ecipoms_inventory_fail 'Supply a username after --owner-username.'; ecipoms_inventory_owner=$2; shift;;
                *) ecipoms_inventory_owner=${ecipoms_inventory_arg#*=};;
            esac;;
        --name|--name=*)
            [ "$ecipoms_inventory_name_seen" -eq 0 ] || ecipoms_inventory_fail 'Supply --name only once.'
            ecipoms_inventory_name_seen=1
            case "$ecipoms_inventory_arg" in
                --name) [ "$#" -ge 2 ] || ecipoms_inventory_fail 'Supply a name after --name.'; ecipoms_inventory_name=$2; shift;;
                *) ecipoms_inventory_name=${ecipoms_inventory_arg#*=};;
            esac;;
        --confirm-demo) [ "$ecipoms_inventory_confirm" -eq 0 ] || ecipoms_inventory_fail 'Supply --confirm-demo only once.'; ecipoms_inventory_confirm=1;;
        --owner-demo) [ "$ecipoms_inventory_demo" -eq 0 ] || ecipoms_inventory_fail 'Supply --owner-demo only once.'; ecipoms_inventory_demo=1;;
        --help|-h) ecipoms_inventory_help; exit 0;;
        *) ecipoms_inventory_fail "Unknown argument: $ecipoms_inventory_arg";;
    esac
    shift
done
[ -n "$ecipoms_inventory_owner" ] || ecipoms_inventory_fail 'Supply the username of an existing active Business Owner with --owner-username. No password is needed in this command.'
[ "$ecipoms_inventory_confirm" -eq 1 ] || ecipoms_inventory_fail 'Read docs/TEACHER_WALKTHROUGH_v0.7.9.md, then include --confirm-demo to acknowledge fictional records in this classroom database and its reports.'
if [ "$ecipoms_inventory_demo" -eq 1 ]; then
    ecipoms_demo_root=$ecipoms_inventory_root
    . "$ecipoms_demo_root/deploy/owner-demo/common.sh"
    ecipoms_demo_name=$ecipoms_inventory_name
    ecipoms_demo_identity
    ecipoms_demo_read_profile
    [ -f "$ecipoms_demo_profile/initialized" ] && [ ! -L "$ecipoms_demo_profile/initialized" ] && [ "$(cat "$ecipoms_demo_profile/initialized")" = "$ecipoms_demo_project" ] || ecipoms_inventory_fail 'The selected owner demo has not completed setup. No data was changed.'
    ecipoms_demo_docker
    ecipoms_demo_verify_image
    ecipoms_demo_verify_config
    ecipoms_demo_owned_resources
    ecipoms_inventory_project=$ecipoms_demo_project
else
    [ "$ecipoms_inventory_name_seen" -eq 0 ] || ecipoms_inventory_fail '--name applies only with --owner-demo. No installation was selected.'
    for ecipoms_inventory_path in storage storage/private; do
        [ -d "$ecipoms_inventory_path" ] && [ ! -L "$ecipoms_inventory_path" ] || ecipoms_inventory_fail 'Run this from the updated existing classroom installation, or use --owner-demo for a separate demo.'
    done
    for ecipoms_inventory_path in storage/private/fresh-install.started storage/private/fresh-install.complete storage/private/lan-app.env storage/private/lan-compose.env; do
        [ -f "$ecipoms_inventory_path" ] && [ ! -L "$ecipoms_inventory_path" ] || ecipoms_inventory_fail 'The completed classroom profile is missing or linked. No service or data was changed.'
    done
    ecipoms_inventory_project=ec-ipoms-fresh-063
    [ "$(cat storage/private/fresh-install.started)" = "$ecipoms_inventory_project" ] && [ "$(cat storage/private/fresh-install.complete)" = "$ecipoms_inventory_project" ] && [ "$(sed -n 's/^COMPOSE_PROJECT_NAME=//p' storage/private/lan-compose.env)" = "$ecipoms_inventory_project" ] || ecipoms_inventory_fail 'The saved classroom project does not match. No data was changed.'
    command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1 || ecipoms_inventory_fail 'Start Docker Desktop and the existing system before loading the samples.'
    docker volume inspect "${ecipoms_inventory_project}_ec_ipoms_mysql" >/dev/null 2>&1 || ecipoms_inventory_fail 'The existing classroom database volume is missing. It will not be recreated.'
fi
# Resolve only an already running application container by its exact Compose labels.
# Direct exec avoids Compose environment overrides and never creates services or volumes.
ecipoms_inventory_container=$(docker ps -q \
    --filter "label=com.docker.compose.project=$ecipoms_inventory_project" \
    --filter 'label=com.docker.compose.service=app' \
    --filter 'label=com.docker.compose.oneoff=False')
case "$ecipoms_inventory_container" in
    ''|*[!a-f0-9]*) ecipoms_inventory_fail 'Expected exactly one running app for the selected project. Start that installation normally, then retry.';;
esac
ecipoms_inventory_expected=$(cat VERSION)
ecipoms_inventory_running=$(docker exec "$ecipoms_inventory_container" php -r 'echo trim((string)file_get_contents("/app/VERSION"));')
[ "$ecipoms_inventory_running" = "$ecipoms_inventory_expected" ] || ecipoms_inventory_fail "The running app is v$ecipoms_inventory_running, but this source is v$ecipoms_inventory_expected. Complete the update before loading samples."
printf 'Loading fictional classroom inventory in %s under owner %s.\n' "$ecipoms_inventory_project" "$ecipoms_inventory_owner"
docker exec "$ecipoms_inventory_container" php /app/bin/console.php seed-classroom-inventory \
    --config=/run/ecipoms/app.env "--owner-username=$ecipoms_inventory_owner" --confirm-demo=1
printf '%s\n' 'Open Inventory and search for Sample. The saved run date and record references are shown above.'
