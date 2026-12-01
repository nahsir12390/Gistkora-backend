#!/usr/bin/env bash
set -eu

if [[ "${RUN_DATABASE_MIGRATIONS:-false}" == true ]]; then
    su -s /bin/sh www-data -c 'php artisan migrate --force'
fi

if [[ "${PRIVATE_MESSAGING_REALTIME_ENABLED:-false}" != true ]]; then
    exec apache2-foreground
fi

: "${REVERB_APP_ID:?Set REVERB_APP_ID}"
: "${REVERB_APP_KEY:?Set REVERB_APP_KEY}"
: "${REVERB_APP_SECRET:?Set REVERB_APP_SECRET}"

# Render terminates TLS. Only WebSocket upgrades reach Reverb publicly through Apache.
export REVERB_HOST=127.0.0.1 REVERB_PORT=8080 REVERB_SCHEME=http
export BROADCAST_CONNECTION=reverb
su -s /bin/sh www-data -c 'exec php artisan reverb:start --host=127.0.0.1 --port=8080' &
reverb=$!
apache2-foreground &
apache=$!
trap 'kill "$apache" "$reverb" 2>/dev/null || true' EXIT
trap 'exit 143' TERM
trap 'exit 130' INT
wait -n "$apache" "$reverb"
