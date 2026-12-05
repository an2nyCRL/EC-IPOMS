#!/bin/sh
set -eu
if [ "${1:-}" = "apache2-foreground" ]; then
    mkdir -p /app/storage/sessions
    chown www-data:www-data /app/storage /app/storage/sessions
    chmod 700 /app/storage/sessions
    # Preserve shared app sessions and publish the reviewed runtime profile atomically.
    ecipoms_runtime_temp=$(mktemp /app/storage/runtime-app.XXXXXX)
    install -m 600 -o www-data -g www-data /run/ecipoms/app.env "$ecipoms_runtime_temp"
    mv -f "$ecipoms_runtime_temp" /app/storage/runtime-app.env
    export ECIPOMS_CONFIG=/app/storage/runtime-app.env
fi
exec docker-php-entrypoint "$@"
