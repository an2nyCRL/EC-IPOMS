#!/bin/sh
# New, isolated installation only. Never upgrades or erases a database.
set -eu
ecipoms_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ecipoms_dir"
ecipoms_host=''
ecipoms_port=8447
ecipoms_owner_email=''
for ecipoms_arg in "$@"; do
  case "$ecipoms_arg" in
    --host=*) ecipoms_host=${ecipoms_arg#--host=} ;;
    --port=*) ecipoms_port=${ecipoms_arg#--port=} ;;
    --owner-email=*) ecipoms_owner_email=${ecipoms_arg#--owner-email=} ;;
    --controls=0|--controls=1) printf '%s\n' 'POS Controls were removed. This legacy option is ignored; manage startup from the host computer.' ;;
    --help) printf '%s\n' 'Usage: sh setup-fresh.sh --host=LAPTOP_PRIVATE_IPV4 --owner-email=OWNER_EMAIL [--port=8447]' 'Creates an isolated database and selects the first-owner mailbox. The owner completes an email link on the sign-in page. Gmail is not configured.'; exit 0 ;;
    *) printf 'Unknown option: %s\n' "$ecipoms_arg" >&2; exit 2 ;;
  esac
done
if ! printf '%s\n' "$ecipoms_host" | awk -F. 'NF==4 {for(i=1;i<=4;i++) if($i !~ /^[0-9]+$/ || $i+0>255 || length($i)>3 || (length($i)>1 && substr($i,1,1)=="0")) exit 1; if($1==10 || ($1==172 && $2>=16 && $2<=31) || ($1==192 && $2==168)) exit 0; exit 1} NF!=4 {exit 1}'; then
  printf '%s\n' 'Use the actual private IPv4 address of this laptop, for example --host=192.168.1.50. Do not include https:// or a port.' >&2; exit 2
fi
case "$ecipoms_port" in ''|*[!0-9]*) printf '%s\n' 'Port must be an integer from 1024 to 65535.' >&2; exit 2 ;; esac
case "$ecipoms_port" in 0*) printf '%s\n' 'Port must not have a leading zero.' >&2; exit 2 ;; esac
if [ "${#ecipoms_port}" -gt 5 ] || [ "$ecipoms_port" -lt 1024 ] || [ "$ecipoms_port" -gt 65535 ]; then printf '%s\n' 'Port must be from 1024 to 65535.' >&2; exit 2; fi
if [ -e storage/private/fresh-install.complete ] || [ -L storage/private/fresh-install.complete ]; then
  if [ -L storage ] || [ -L storage/private ] || [ -L storage/private/fresh-install.complete ] ||
     [ ! -f storage/private/fresh-install.complete ] ||
     [ "$(cat storage/private/fresh-install.complete)" != 'ec-ipoms-fresh-063' ] ||
     [ ! -f storage/private/lan-app.env ] || [ ! -f storage/private/lan-compose.env ] ||
     [ ! -f storage/private/worker.env ]; then
    printf '%s\n' 'The completion marker or saved configuration is incomplete. Preserve this folder; no setup was attempted.' >&2; exit 1
  fi
  printf '%s\n' 'Fresh setup was already completed. No keys, accounts, data or configuration were changed.' 'Use: sh start-fresh.sh' 'Use the saved address; changing --host here does not reconfigure an existing installation.'
  exit 0
fi
if ! printf '%s\n' "$ecipoms_owner_email" | awk 'NR != 1 {bad=1} NR == 1 {if(length($0)>254 || $0 !~ /^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z][A-Za-z]+$/)bad=1} END {exit bad?1:0}'; then
  printf '%s\n' 'Provide the Business Owner mailbox explicitly, for example --owner-email=owner@example.com. No owner account is created until its email link is confirmed.' >&2; exit 2
fi
if [ -e .env ] || [ -L .env ] || [ -L storage ] || [ -e storage/private ] || [ -L storage/private ]; then
  printf '%s\n' 'This folder already contains private configuration or an incomplete setup. Nothing was reset.' 'Preserve it. Use an untouched extracted bundle only for a new installation; review FRESH_START.md if setup was interrupted.' >&2; exit 1
fi
for ecipoms_file in compose.fresh.yaml deploy/fresh/bootstrap.yaml deploy/fresh/configure.php start-fresh.sh; do
  if [ ! -f "$ecipoms_file" ] || [ -L "$ecipoms_file" ]; then printf 'Missing or linked bundle file: %s\n' "$ecipoms_file" >&2; exit 1; fi
done
if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then printf '%s\n' 'Open Docker Desktop and wait for its engine, then retry.' >&2; exit 1; fi
docker compose version >/dev/null
ecipoms_containers=$(docker ps -aq --filter label=com.docker.compose.project=ec-ipoms-fresh-063)
ecipoms_volumes=$(docker volume ls --format '{{.Name}}')
ecipoms_networks=$(docker network ls --format '{{.Name}}')
if [ -n "$ecipoms_containers" ] || printf '%s\n%s\n' "$ecipoms_volumes" "$ecipoms_networks" | awk '/^ec-ipoms-fresh-063(_|$)/ {found=1} END {exit found?0:1}'; then
  printf '%s\n' 'The ec-ipoms-fresh-063 project, volume or network already exists. It was not changed.' 'Return to its original folder and use start-fresh.sh. This installer never erases or reseeds it.' >&2; exit 1
fi
ecipoms_network_ids=$(docker network ls -q)
if [ -n "$ecipoms_network_ids" ]; then
  # Docker returns whitespace-separated network IDs; intentional splitting only here.
  ecipoms_subnets=$(docker network inspect --format '{{range .IPAM.Config}}{{println .Subnet}}{{end}}' $ecipoms_network_ids)
  if ! printf '%s\n' "$ecipoms_subnets" | awk '
    function ip(s,a,n,i,v){n=split(s,a,"."); if(n!=4)return -1; v=0; for(i=1;i<=4;i++){if(a[i]!~/^[0-9]+$/||a[i]>255)return -1;v=v*256+a[i]} return v}
    BEGIN {lo=ip("172.30.91.0"); hi=lo+255}
    {n=split($0,p,"/"); v=ip(p[1]); if(n!=2||v<0||p[2]!~/^[0-9]+$/||p[2]>32)next; size=2^(32-p[2]); start=int(v/size)*size; if(start<=hi && start+size-1>=lo)bad=1}
    END {exit bad?1:0}'; then
    printf '%s\n' 'Docker network 172.30.91.0/24 overlaps an existing network. No setup was started; review the network configuration first.' >&2; exit 1
  fi
fi
ecipoms_ports=$(docker ps --format '{{.Ports}}')
if printf '%s\n' "$ecipoms_ports" | awk -v port="$ecipoms_port" 'index($0,":"port"->"){found=1} END{exit found?0:1}'; then
  printf 'Port %s is already published by a container. Choose another --port value.\n' "$ecipoms_port" >&2; exit 1
fi
if command -v lsof >/dev/null 2>&1 && lsof -nP -iTCP:"$ecipoms_port" -sTCP:LISTEN >/dev/null 2>&1; then
  printf 'Port %s already has a host listener. Choose another --port value.\n' "$ecipoms_port" >&2; exit 1
fi
# Only now create state. An interruption preserves every file and database for diagnosis.
umask 077
mkdir -p storage/private
printf '%s\n' 'ec-ipoms-fresh-063' > storage/private/fresh-install.started
ecipoms_bootstrap() { docker compose -p ec-ipoms-fresh-063 -f deploy/fresh/bootstrap.yaml "$@"; }
ecipoms_setup() { ecipoms_bootstrap run --rm --no-deps -T --user "$(id -u):$(id -g)" setup "$@"; }
printf '%s\n' 'Building the isolated teaching tools. Internet is needed for Docker images and pinned dependencies.'
ecipoms_bootstrap build setup
ecipoms_bootstrap up -d --wait --wait-timeout 180 db
ecipoms_setup composer install --no-dev --no-interaction --prefer-dist
ecipoms_setup php bin/console.php keys
ecipoms_setup php deploy/fresh/configure.php prepare
ecipoms_setup php bin/console.php migrate --config=/app/.env
ecipoms_setup php bin/console.php configure-owner --config=/app/.env --email="$ecipoms_owner_email"
ecipoms_setup php bin/console.php prepare-cafe --fresh=1 --config=/app/.env
ecipoms_setup php bin/console.php configure-lan --config=/app/.env --host="$ecipoms_host" --port="$ecipoms_port" --project=ec-ipoms-fresh-063 --demo=1
ecipoms_setup php deploy/fresh/configure.php network
ecipoms_setup php bin/console.php doctor --config=/app/storage/private/lan-app.env
ecipoms_setup php bin/console.php audit-check --config=/app/storage/private/lan-app.env
ecipoms_setup php bin/console.php mail-check --worker=/app/storage/private/worker.env
sh ./start-fresh.sh --build
ecipoms_copied=0
ecipoms_attempt=0
while [ "$ecipoms_attempt" -lt 15 ]; do
  if docker compose -p ec-ipoms-fresh-063 --env-file storage/private/lan-compose.env -f compose.fresh.yaml cp proxy:/data/caddy/pki/authorities/local/root.crt ./ecipoms-local-ca.crt >/dev/null 2>&1; then ecipoms_copied=1; break; fi
  ecipoms_attempt=$((ecipoms_attempt+1))
  sleep 2
done
if [ "$ecipoms_copied" != '1' ]; then
  printf '%s\n' 'The stack was started but the public certificate is not ready. Preserve it and follow the certificate recovery step in FRESH_START.md.' >&2; exit 1
fi
printf '%s\n' 'ec-ipoms-fresh-063' > storage/private/fresh-install.complete
printf '\nFresh teaching setup completed. Open: https://%s:%s\n' "$ecipoms_host" "$ecipoms_port"
printf '%s\n' 'Public CA to install on laptop/phone: ecipoms-local-ca.crt' 'Open Set up Business Owner on the sign-in page using the mailbox selected above. Confirm its email link and choose your password.' 'Employees register with their own email links and wait for the owner to approve their roles.' 'The supplied 91-item cafe menu was prepared automatically. Review Menu and receive your actual stock in Inventory. See FRESH_START.md.' 'Email currently uses private local files. Configure the separate sender before expecting inbox delivery.' 'Later starts: sh start-fresh.sh'
