#!/bin/sh
set -eu
ecipoms_demo_root=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
cd "$ecipoms_demo_root"
. "$ecipoms_demo_root/deploy/owner-demo/common.sh"
ecipoms_demo_name=default
ecipoms_demo_port=8092
ecipoms_demo_owner_email=
ecipoms_demo_smtp=
while [ "$#" -gt 0 ]; do
    ecipoms_demo_arg=$1
    case "$ecipoms_demo_arg" in
        --name|--port|--owner-email|--smtp-from)
            [ "$#" -ge 2 ] && [ -n "$2" ] || ecipoms_demo_fail "Supply a value after $ecipoms_demo_arg."
            case "$ecipoms_demo_arg" in --name) ecipoms_demo_name=$2;; --port) ecipoms_demo_port=$2;; --owner-email) ecipoms_demo_owner_email=$2;; --smtp-from) ecipoms_demo_smtp=$2;; esac
            shift 2; continue;;
        --name=*) ecipoms_demo_name=${ecipoms_demo_arg#*=};;
        --port=*) ecipoms_demo_port=${ecipoms_demo_arg#*=};;
        --owner-email=*) ecipoms_demo_owner_email=${ecipoms_demo_arg#*=};;
        --smtp-from=*) ecipoms_demo_smtp=${ecipoms_demo_arg#*=};;
        --help|-h) printf '%s\n' 'Usage: sh setup-owner-demo.sh --owner-email=REAL_EMAIL --smtp-from=/private/worker.env [--name=class2] [--port=8092]' 'Creates a new isolated localhost demo. Existing profiles and Docker resources are never overwritten.'; exit 0;;
        *) ecipoms_demo_fail "Unknown argument: $ecipoms_demo_arg";;
    esac
    shift
done
[ -n "$ecipoms_demo_owner_email" ] && [ -n "$ecipoms_demo_smtp" ] || ecipoms_demo_fail 'Supply --owner-email=YOUR_REAL_EMAIL and --smtp-from=/path/to/private/smtp.env. See docs/OWNER_DEMO_v0.7.3.md.'
ecipoms_demo_identity
ecipoms_demo_port_check
[ ! -e "$ecipoms_demo_profile" ] && [ ! -L "$ecipoms_demo_profile" ] || ecipoms_demo_fail 'That demo profile already exists. Use start-owner-demo.sh to resume, or choose a new --name to demonstrate a fresh first owner. Nothing was overwritten.'
[ -f "$ecipoms_demo_smtp" ] && [ ! -L "$ecipoms_demo_smtp" ] && [ -r "$ecipoms_demo_smtp" ] || ecipoms_demo_fail 'The SMTP source must be an existing readable regular private file, not a symbolic link.'
ecipoms_demo_smtp_dir=$(CDPATH= cd -- "$(dirname -- "$ecipoms_demo_smtp")" && pwd -P)
ecipoms_demo_smtp="$ecipoms_demo_smtp_dir/$(basename -- "$ecipoms_demo_smtp")"
case "$ecipoms_demo_smtp" in *,*|*'
'*) ecipoms_demo_fail 'The SMTP file path must not contain commas or line breaks.';; esac
ecipoms_demo_docker
ecipoms_demo_unused_resources
ecipoms_demo_port_free
umask 077
if [ ! -d "$ecipoms_demo_root/storage" ]; then mkdir "$ecipoms_demo_root/storage"; fi
if [ ! -d "$ecipoms_demo_parent" ]; then mkdir "$ecipoms_demo_parent"; fi
mkdir "$ecipoms_demo_profile" || ecipoms_demo_fail 'Could not reserve a new demo directory. No existing profile will be overwritten.'
printf '%s\n' "Preparing $ecipoms_demo_project at http://localhost:$ecipoms_demo_port." 'Existing café files and Docker projects will not be changed.'
trap 'printf "%s\n" "Setup did not finish. Existing café data was not reset. Preserve this demo profile; choose a new --name for another attempt, or use stop-owner-demo.sh with this name if its database was started." >&2' 0
docker build --label "org.ecipoms.owner-demo=$ecipoms_demo_project" -t "$ecipoms_demo_image" -f deploy/owner-demo/Dockerfile .
docker run --rm --network none --user "$(id -u):$(id -g)" --entrypoint php \
    --mount "type=bind,source=$ecipoms_demo_profile,target=/profile" \
    --mount "type=bind,source=$ecipoms_demo_smtp,target=/run/ecipoms/smtp-source.env,readonly" \
    "$ecipoms_demo_image" deploy/owner-demo/profile-cli.php create --directory=/profile --name="$ecipoms_demo_name" --port="$ecipoms_demo_port" --owner-email="$ecipoms_demo_owner_email" --smtp-from=/run/ecipoms/smtp-source.env
ecipoms_demo_read_profile
ecipoms_demo_compose config --quiet
ecipoms_demo_compose up -d --wait --wait-timeout 180 db
ecipoms_demo_tools() { ecipoms_demo_compose run --rm --no-deps -T --user "$(id -u):$(id -g)" tools "$@"; }
ecipoms_demo_tools bin/console.php migrate --config=/run/ecipoms/demo/app.env
ecipoms_demo_tools bin/console.php configure-owner --config=/run/ecipoms/demo/app.env --email="$ecipoms_demo_owner_email"
ecipoms_demo_tools bin/console.php prepare-cafe --fresh=1 --config=/run/ecipoms/demo/app.env
ecipoms_demo_tools bin/console.php doctor --config=/run/ecipoms/demo/app.env
ecipoms_demo_tools bin/console.php audit-check --config=/run/ecipoms/demo/app.env
ecipoms_demo_tools bin/console.php mail-check --worker=/run/ecipoms/demo/worker.env
ecipoms_demo_tools deploy/owner-demo/profile-cli.php initialize --directory=/run/ecipoms/demo --name="$ecipoms_demo_name"
sh "$ecipoms_demo_root/start-owner-demo.sh" --name="$ecipoms_demo_name"
trap - 0
printf '\n%s\n' 'Fresh owner demo ready. No staff or default owner account was created.' "Open http://localhost:$ecipoms_demo_port in a dedicated private browser window on this Mac." "Choose Set up Business Owner and enter $ecipoms_demo_owner_email." 'Copy the emailed link into that same private window within 5 minutes, then choose your password.' 'The localhost link works on this Mac only; it is not a remote or Tailscale address.'
