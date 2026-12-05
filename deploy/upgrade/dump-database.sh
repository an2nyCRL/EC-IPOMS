#!/bin/sh
# Run only inside the existing bundled db container. SQL never passes through host stdout.
set -eu
umask 077
ecipoms_dump=${1:-}
case "$ecipoms_dump" in /tmp/ecipoms-upgrade-*.sql) ;; *) printf '%s\n' 'Invalid private dump path.' >&2; exit 1 ;; esac
ecipoms_name=${ecipoms_dump#/tmp/}
case "$ecipoms_name" in *[!a-zA-Z0-9._-]*) printf '%s\n' 'Invalid private dump filename.' >&2; exit 1 ;; esac
[ "${MYSQL_DATABASE:-}" = 'ec_ipoms' ] && [ -n "${MYSQL_ROOT_PASSWORD:-}" ] || { printf '%s\n' 'Bundled database configuration does not match.' >&2; exit 1; }
case "$MYSQL_ROOT_PASSWORD" in *'
'*|*''*) printf '%s\n' 'The saved database credential needs a reviewed backup method.' >&2; exit 1 ;; esac
[ ! -e "$ecipoms_dump" ] && [ ! -L "$ecipoms_dump" ] && [ ! -e "$ecipoms_dump.part" ] && [ ! -L "$ecipoms_dump.part" ] && [ ! -e "$ecipoms_dump.sha256" ] && [ ! -L "$ecipoms_dump.sha256" ] || { printf '%s\n' 'Refusing to overwrite a previous dump.' >&2; exit 1; }
ecipoms_defaults=$(mktemp /tmp/ecipoms-dump-client.XXXXXX)
trap 'rm -f "$ecipoms_defaults"' 0
trap 'exit 130' INT
trap 'exit 143' HUP TERM
ecipoms_escaped=$(printf '%s' "$MYSQL_ROOT_PASSWORD" | sed 's/\\/\\\\/g; s/"/\\"/g')
printf '[client]\nuser=root\npassword="%s"\n' "$ecipoms_escaped" > "$ecipoms_defaults"
unset ecipoms_escaped
mysqldump --defaults-extra-file="$ecipoms_defaults" --single-transaction --quick --skip-lock-tables --routines --events --triggers --hex-blob --no-tablespaces --set-gtid-purged=OFF --column-statistics=0 --default-character-set=utf8mb4 --databases "$MYSQL_DATABASE" > "$ecipoms_dump.part"
[ -s "$ecipoms_dump.part" ] || { printf '%s\n' 'Database dump was empty; no migration may start.' >&2; exit 1; }
mv "$ecipoms_dump.part" "$ecipoms_dump"
sha256sum "$ecipoms_dump" | awk '{print $1}' > "$ecipoms_dump.sha256"
printf '%s\n' 'Private database dump completed inside the existing database container.'
