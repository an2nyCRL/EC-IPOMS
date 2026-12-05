#!/bin/sh
# Explicitly install or disable the published teacher accounts in one demo host.
set -eu
ecipoms_teacher_root=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
cd "$ecipoms_teacher_root"
ecipoms_teacher_fail() { printf '%s\n' "$*" >&2; exit 1; }
ecipoms_teacher_help() {
    printf '%s\n' \
      'Usage: sh setup-teacher-accounts.sh [--disable] [--owner-demo [--name NAME]]' \
      'Default: the existing ec-ipoms-fresh-063 classroom installation, including its saved remote profile.' \
      'Creates six dedicated accounts with the published classroom passwords in docs/TEACHER_ACCOUNTS_v0.7.11.md.' \
      'Running this command explicitly enables those public demonstration credentials; demo configuration and an existing usable owner are required.' \
      'Existing accounts, passwords and business records are preserved. A repeat never resets or reactivates an account.' \
      '--disable: deactivate and revoke only these six accounts, keeping their history and another usable owner.' \
      '--owner-demo: select a separate completed owner demo (default name: default), after its first owner has registered.' \
      'No service, database volume or private configuration is created, rebuilt, stopped or reset by this launcher.'
}
ecipoms_teacher_disable=0
ecipoms_teacher_demo=0
ecipoms_teacher_name=default
ecipoms_teacher_name_seen=0
while [ "$#" -gt 0 ]; do
    ecipoms_teacher_arg=$1
    case "$ecipoms_teacher_arg" in
        --name|--name=*)
            [ "$ecipoms_teacher_name_seen" -eq 0 ] || ecipoms_teacher_fail 'Supply --name only once.'
            ecipoms_teacher_name_seen=1
            case "$ecipoms_teacher_arg" in
                --name) [ "$#" -ge 2 ] && [ -n "$2" ] || ecipoms_teacher_fail 'Supply a name after --name.'; ecipoms_teacher_name=$2; shift;;
                *) ecipoms_teacher_name=${ecipoms_teacher_arg#*=};;
            esac;;
        --disable) [ "$ecipoms_teacher_disable" -eq 0 ] || ecipoms_teacher_fail 'Supply --disable only once.'; ecipoms_teacher_disable=1;;
        --owner-demo) [ "$ecipoms_teacher_demo" -eq 0 ] || ecipoms_teacher_fail 'Supply --owner-demo only once.'; ecipoms_teacher_demo=1;;
        --help|-h) ecipoms_teacher_help; exit 0;;
        *) ecipoms_teacher_fail "Unknown argument: $ecipoms_teacher_arg";;
    esac
    shift
done
if [ "$ecipoms_teacher_demo" -eq 1 ]; then
    ecipoms_demo_root=$ecipoms_teacher_root
    . "$ecipoms_demo_root/deploy/owner-demo/common.sh"
    ecipoms_demo_name=$ecipoms_teacher_name
    ecipoms_demo_identity
    ecipoms_demo_read_profile
    [ -f "$ecipoms_demo_profile/initialized" ] && [ ! -L "$ecipoms_demo_profile/initialized" ] && [ "$(cat "$ecipoms_demo_profile/initialized")" = "$ecipoms_demo_project" ] || ecipoms_teacher_fail 'The selected owner demo has not completed setup. No data was changed.'
    ecipoms_demo_docker
    ecipoms_demo_verify_image
    ecipoms_demo_verify_config
    ecipoms_demo_owned_resources
    ecipoms_teacher_project=$ecipoms_demo_project
else
    [ "$ecipoms_teacher_name_seen" -eq 0 ] || ecipoms_teacher_fail '--name applies only with --owner-demo. No installation was selected.'
    for ecipoms_teacher_path in storage storage/private; do
        [ -d "$ecipoms_teacher_path" ] && [ ! -L "$ecipoms_teacher_path" ] || ecipoms_teacher_fail 'Run this from the updated existing classroom installation, or select a separate demo with --owner-demo.'
    done
    for ecipoms_teacher_path in storage/private/fresh-install.started storage/private/fresh-install.complete storage/private/lan-app.env storage/private/lan-compose.env; do
        [ -f "$ecipoms_teacher_path" ] && [ ! -L "$ecipoms_teacher_path" ] || ecipoms_teacher_fail 'The completed classroom profile is missing or linked. No service or data was changed.'
    done
    ecipoms_teacher_project=ec-ipoms-fresh-063
    [ "$(cat storage/private/fresh-install.started)" = "$ecipoms_teacher_project" ] && [ "$(cat storage/private/fresh-install.complete)" = "$ecipoms_teacher_project" ] && [ "$(sed -n 's/^COMPOSE_PROJECT_NAME=//p' storage/private/lan-compose.env)" = "$ecipoms_teacher_project" ] || ecipoms_teacher_fail 'The saved classroom project does not match. No data was changed.'
    command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1 || ecipoms_teacher_fail 'Start Docker Desktop and the existing system before preparing teacher accounts.'
    docker volume inspect "${ecipoms_teacher_project}_ec_ipoms_mysql" >/dev/null 2>&1 || ecipoms_teacher_fail 'The existing classroom database volume is missing. It will not be recreated.'
fi
# Exact labels select one running application, without Compose environment overrides.
ecipoms_teacher_container=$(docker ps -q \
    --filter "label=com.docker.compose.project=$ecipoms_teacher_project" \
    --filter 'label=com.docker.compose.service=app' \
    --filter 'label=com.docker.compose.oneoff=False')
case "$ecipoms_teacher_container" in
    ''|*[!a-f0-9]*) ecipoms_teacher_fail 'Expected exactly one running app for the selected project. Start that installation normally, then retry.';;
esac
ecipoms_teacher_expected=$(cat VERSION)
ecipoms_teacher_running=$(docker exec "$ecipoms_teacher_container" php -r 'echo trim((string)file_get_contents("/app/VERSION"));')
[ "$ecipoms_teacher_running" = "$ecipoms_teacher_expected" ] || ecipoms_teacher_fail "The running app is v$ecipoms_teacher_running, but this source is v$ecipoms_teacher_expected. Finish updating the selected installation before preparing teacher accounts."
ecipoms_teacher_command=prepare-teacher-accounts
if [ "$ecipoms_teacher_disable" -eq 1 ]; then ecipoms_teacher_command=disable-teacher-accounts; fi
printf 'Running %s in classroom project %s.\n' "$ecipoms_teacher_command" "$ecipoms_teacher_project"
docker exec "$ecipoms_teacher_container" php /app/bin/console.php "$ecipoms_teacher_command" \
    --config=/run/ecipoms/app.env --confirm-demo=1
printf '%s\n' 'Teacher account results are shown above. Login details and role exercises: docs/TEACHER_ACCOUNTS_v0.7.11.md.'
