#!/bin/sh
# Data-preserving source update of an existing ec-ipoms-fresh-063 installation.
# The original private configuration and Docker volume identities remain in place.
set -eu
ecipoms_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ecipoms_dir"
case "${1:-}" in ''|--check) ;; --help) printf '%s\n' 'Usage: sh upgrade-system.sh [--check]' '--check builds the new images and runs read-only checks; it does not stop services, migrate or seed.'; exit 0 ;; *) printf '%s\n' 'Usage: sh upgrade-system.sh [--check]' >&2; exit 2 ;; esac
[ "$#" -le 1 ] || { printf '%s\n' 'Choose at most one option.' >&2; exit 2; }
ecipoms_check=${1:-}
ecipoms_phase='host checks'
ecipoms_quieted=0
ecipoms_complete=0
ecipoms_backup=''
ecipoms_fail() { printf '%s\n' "$*" >&2; exit 1; }
ecipoms_regular() { [ -f "$1" ] && [ ! -L "$1" ] || ecipoms_fail "Missing or linked required file: $1. Nothing was reset."; }
ecipoms_setting() {
  awk -v key="$2" 'index($0,key"=")==1 {n++; value=substr($0,length(key)+2)} END {if(n!=1)exit 1; print value}' "$1"
}
for ecipoms_path in storage storage/private; do [ -d "$ecipoms_path" ] && [ ! -L "$ecipoms_path" ] || ecipoms_fail 'Use the existing installation folder with regular private storage.'; done
for ecipoms_path in VERSION .env storage/private/fresh-install.started storage/private/fresh-install.complete storage/private/worker.env storage/private/lan-app.env storage/private/lan-compose.env deploy/fresh/bootstrap.yaml deploy/upgrade/host-files.php deploy/upgrade/dump-database.sh; do ecipoms_regular "$ecipoms_path"; done
ecipoms_release=$(cat VERSION)
printf '%s\n' "$ecipoms_release" | awk 'NR==1 && /^[0-9]+\.[0-9]+\.[0-9]+$/ {ok=1; next} {ok=0} END {exit ok?0:1}' || ecipoms_fail 'The release VERSION file is invalid. Re-extract the complete update source.'
[ "$(cat storage/private/fresh-install.started)" = 'ec-ipoms-fresh-063' ] && [ "$(cat storage/private/fresh-install.complete)" = 'ec-ipoms-fresh-063' ] || ecipoms_fail 'This updater supports the completed ec-ipoms-fresh-063 installation only. Do not run a fresh installer over an existing database.'
ecipoms_profile=lan
ecipoms_controls=0
if [ -e storage/private/remote.prepared.json ] || [ -L storage/private/remote.prepared.json ]; then ecipoms_profile=remote; fi
if [ -e storage/private/control.enabled ] || [ -L storage/private/control.enabled ]; then ecipoms_regular storage/private/control.enabled; ecipoms_controls=1; fi
if [ "$ecipoms_profile" = remote ]; then
  for ecipoms_path in storage/private/remote.prepared.json storage/private/remote-compose.env storage/private/remote-app.env compose.remote.yaml; do ecipoms_regular "$ecipoms_path"; done
  [ "$(ecipoms_setting storage/private/remote-compose.env COMPOSE_PROJECT_NAME)" = 'ec-ipoms-fresh-063' ] || ecipoms_fail 'The saved remote project does not match.'
  ecipoms_remote_host=$(ecipoms_setting storage/private/remote-compose.env ECIPOMS_REMOTE_HOST)
  case "$ecipoms_remote_host" in ''|*[!a-z0-9.-]*) ecipoms_fail 'The saved remote hostname is invalid.' ;; esac
  ecipoms_url="https://$ecipoms_remote_host"
  # The saved remote manifest decides whether a historical remote-control profile
  # exists. A retired local control marker does not imply one was ever created.
else
  ecipoms_regular compose.fresh.yaml
  [ "$(ecipoms_setting storage/private/lan-compose.env COMPOSE_PROJECT_NAME)" = 'ec-ipoms-fresh-063' ] || ecipoms_fail 'The saved LAN project does not match.'
  ecipoms_lan_host=$(ecipoms_setting storage/private/lan-compose.env ECIPOMS_LAN_HOST)
  ecipoms_https_port=$(ecipoms_setting storage/private/lan-compose.env ECIPOMS_HTTPS_PORT)
  case "$ecipoms_lan_host" in ''|*[!a-z0-9.-]*) ecipoms_fail 'The saved LAN hostname is invalid.' ;; esac
  case "$ecipoms_https_port" in ''|*[!0-9]*) ecipoms_fail 'The saved HTTPS port is invalid.' ;; esac
  ecipoms_url="https://$ecipoms_lan_host:$ecipoms_https_port"
  if [ "$ecipoms_controls" = 1 ]; then
    for ecipoms_path in storage/private/control-app.env storage/private/control-worker.env; do ecipoms_regular "$ecipoms_path"; done
  fi
fi
ecipoms_compose() {
  if [ "$ecipoms_profile" = remote ]; then
    ECIPOMS_REMOTE_HOST="$ecipoms_remote_host" docker compose -p ec-ipoms-fresh-063 --env-file storage/private/remote-compose.env -f compose.remote.yaml "$@"
  else
    ECIPOMS_LAN_HOST="$ecipoms_lan_host" ECIPOMS_HTTPS_PORT="$ecipoms_https_port" docker compose -p ec-ipoms-fresh-063 --env-file storage/private/lan-compose.env -f compose.fresh.yaml "$@"
  fi
}
# Match only retired writers in this preserved Compose project. The SMS service
# is absent from the new Compose model, so retire its existing containers by ID.
ecipoms_retired_ids() {
  docker ps -a --filter 'label=com.docker.compose.project=ec-ipoms-fresh-063' --filter "label=com.docker.compose.service=$1" --format '{{.ID}}'
}
ecipoms_retire_writers() {
  for ecipoms_retired in control-runner control-web sms-worker; do
    ecipoms_retired_list=$(ecipoms_retired_ids "$ecipoms_retired") || return 1
    for ecipoms_retired_id in $ecipoms_retired_list; do
      case "$ecipoms_retired_id" in ''|*[!a-f0-9]*) return 1 ;; esac
      ecipoms_retired_identity=$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.service"}}' "$ecipoms_retired_id") || return 1
      [ "$ecipoms_retired_identity" = "ec-ipoms-fresh-063|$ecipoms_retired" ] || return 1
      docker update --restart=no "$ecipoms_retired_id" >/dev/null || return 1
      docker stop --timeout 60 "$ecipoms_retired_id" >/dev/null || return 1
    done
  done
}
ecipoms_bootstrap() { docker compose -p ec-ipoms-fresh-063 -f deploy/fresh/bootstrap.yaml "$@"; }
ecipoms_helper() { ecipoms_bootstrap run --rm --no-deps -T --user "$(id -u):$(id -g)" setup php deploy/upgrade/host-files.php "$@"; }
ecipoms_console() { ecipoms_compose run --rm --no-deps -T app php bin/console.php "$1" --config=/run/ecipoms/app.env; }
ecipoms_idle() { ecipoms_compose run --rm --no-deps -T app php deploy/upgrade/host-files.php check-database /run/ecipoms/app.env; }
ecipoms_stopped() {
  ecipoms_running=$(ecipoms_compose ps --status running --services) || return 1
  if printf '%s\n' "$ecipoms_running" | awk '/^(app|mail-worker|sms-worker|control-web|control-runner)$/ {found=1} END {exit found?0:1}'; then return 1; fi
  for ecipoms_retired in control-runner control-web sms-worker; do
    ecipoms_retired_running=$(docker ps --filter 'label=com.docker.compose.project=ec-ipoms-fresh-063' --filter "label=com.docker.compose.service=$ecipoms_retired" --format '{{.ID}}') || return 1
    [ -z "$ecipoms_retired_running" ] || return 1
  done
}
ecipoms_stop() {
  # Retire the runner before stopping app so it cannot restart app during backup.
  ecipoms_retire_writers || return 1
  ecipoms_compose stop --timeout 60 app mail-worker || return 1
  ecipoms_stopped
}
ecipoms_exit() {
  ecipoms_code=$1
  trap - 0 HUP INT TERM
  if [ "$ecipoms_code" -ne 0 ] && [ "$ecipoms_quieted" = 1 ] && [ "$ecipoms_complete" = 0 ]; then
    set +e
    if ecipoms_stop; then printf '%s\n' 'Application, mail, SMS and control writers are stopped. The database and tunnel were retained.' >&2
    else printf '%s\n' 'Writer shutdown could not be confirmed. Keep users out and inspect Docker before any restart.' >&2; fi
    printf 'Upgrade stopped during: %s\n' "$ecipoms_phase" >&2
    if [ -n "$ecipoms_backup" ]; then printf 'Retained private backup directory: %s\n' "$ecipoms_backup" >&2; fi
    printf '%s\n' 'Resolve the reported cause, then rerun: sh upgrade-system.sh' 'Do not run setup-fresh, seed commands, or remove volumes. See the current release update guide for phase-specific recovery.' >&2
  fi
  rmdir storage/private/upgrade.lock 2>/dev/null || :
  exit "$ecipoms_code"
}
command -v docker >/dev/null 2>&1 || ecipoms_fail 'Open Docker Desktop / Docker Engine on the hosting laptop first.'
[ "$(docker info --format '{{.OSType}}')" = linux ] || ecipoms_fail 'Use the existing Docker engine with Linux containers.'
docker compose version >/dev/null
docker volume inspect ec-ipoms-fresh-063_ec_ipoms_mysql >/dev/null 2>&1 || ecipoms_fail 'The existing MySQL volume is missing. No replacement database was created.'
if [ "$ecipoms_profile" = remote ]; then docker volume inspect ec-ipoms-fresh-063_ec_ipoms_remote_tailscale >/dev/null 2>&1 || ecipoms_fail 'The saved tunnel state volume is missing. No new remote identity was created.'; fi
ecipoms_compose config --quiet
ecipoms_db_id=$(ecipoms_compose ps -aq db)
case "$ecipoms_db_id" in ''|*[!a-f0-9]*) ecipoms_fail 'An unambiguous existing db container is required. Start the saved installation before upgrading.' ;; esac
ecipoms_db_identity=$(docker inspect --format '{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$ecipoms_db_id")
[ "$ecipoms_db_identity" = 'true|ec-ipoms-fresh-063|ec-ipoms-fresh-063_ec_ipoms_mysql' ] || ecipoms_fail 'The running database container does not use the expected preserved project and volume.'
if [ "$ecipoms_profile" = remote ]; then
  ecipoms_tunnel_id=$(ecipoms_compose ps -aq remote-tunnel)
  case "$ecipoms_tunnel_id" in ''|*[!a-f0-9]*) ecipoms_fail 'The saved remote-tunnel container is missing or ambiguous. Start the existing remote installation before upgrading.' ;; esac
  ecipoms_tunnel_identity=$(docker inspect --format '{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{range .Mounts}}{{if eq .Destination "/var/lib/tailscale"}}{{.Name}}{{end}}{{end}}' "$ecipoms_tunnel_id")
  [ "$ecipoms_tunnel_identity" = 'true|ec-ipoms-fresh-063|ec-ipoms-fresh-063_ec_ipoms_remote_tailscale' ] || ecipoms_fail 'The saved remote tunnel is stopped or uses another state volume. Start the existing remote installation and check its saved identity before upgrading.'
fi
umask 077
mkdir storage/private/upgrade.lock 2>/dev/null || ecipoms_fail 'Another upgrade is running, or an interrupted upgrade lock remains. Review the current release update guide; nothing was reset.'
trap 'ecipoms_exit $?' 0
trap 'exit 130' INT
trap 'exit 143' HUP TERM
ecipoms_phase='building new images before downtime'
printf 'Preparing v%s for the saved %s profile. Current services remain running during the build.\n' "$ecipoms_release" "$ecipoms_profile"
ecipoms_bootstrap build setup
ecipoms_helper check-files "$ecipoms_profile" "$ecipoms_controls"
ecipoms_compose build app mail-worker
ecipoms_phase='read-only checks'
ecipoms_console upgrade-check
ecipoms_idle
if [ "$ecipoms_check" = '--check' ]; then printf '%s\n' 'Read-only checks passed. Services, accounts, profiles and database contents were not changed.'; ecipoms_complete=1; exit 0; fi
ecipoms_run="$(date -u '+%Y%m%dT%H%M%SZ')-$$"
ecipoms_backup="storage/private/upgrade-backups/$ecipoms_run"
ecipoms_dump="/tmp/ecipoms-upgrade-$ecipoms_run.sql"
ecipoms_dump_script="/tmp/ecipoms-upgrade-$ecipoms_run.sh"
ecipoms_phase='stopping writers for a coherent backup'
ecipoms_quieted=1
ecipoms_stop
ecipoms_idle
ecipoms_phase='copying preserved private configuration'
ecipoms_helper snapshot "$ecipoms_run" "$ecipoms_profile" "$ecipoms_controls"
ecipoms_phase='creating and verifying database backup'
ecipoms_compose cp deploy/upgrade/dump-database.sh "db:$ecipoms_dump_script"
ecipoms_compose exec -T db sh "$ecipoms_dump_script" "$ecipoms_dump"
ecipoms_compose cp "db:$ecipoms_dump" "$ecipoms_backup/database.sql"
ecipoms_compose cp "db:$ecipoms_dump.sha256" "$ecipoms_backup/database.sha256"
ecipoms_helper verify-backup "$ecipoms_run"
ecipoms_compose exec -T db rm -f "$ecipoms_dump_script" "$ecipoms_dump" "$ecipoms_dump.sha256"
ecipoms_stopped
ecipoms_console upgrade-check
ecipoms_phase='applying additive migrations through 014'
ecipoms_console migrate
ecipoms_phase='preparing supplied menu, draft stock definitions and customer summaries'
ecipoms_console prepare-cafe
ecipoms_phase='verifying the audit chain'
ecipoms_console audit-check
ecipoms_phase='restarting updated services in the saved profile'
ecipoms_compose up -d --no-build --no-deps --force-recreate --wait --wait-timeout 180 app mail-worker
# Reload the proxy routing that no longer targets the retired control service.
ecipoms_compose up -d --no-build --no-deps --force-recreate --wait --wait-timeout 180 proxy
ecipoms_helper complete "$ecipoms_run"
ecipoms_complete=1
ecipoms_compose ps
printf 'Updated v%s at the existing address: %s\n' "$ecipoms_release" "$ecipoms_url"
printf 'Private database and configuration backup: %s\n' "$ecipoms_backup"
printf '%s\n' 'Keep that backup private and copy it to protected off-device storage. Complete a restore drill separately.' 'The saved Gmail settings and tunnel identity were retained. This upgrade does not test email delivery or remote-device access.' 'POS Controls has been removed. Start Docker and the saved installation on the hosting laptop before using tablets or phones.'
