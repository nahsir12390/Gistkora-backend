#!/usr/bin/env bash
set -eu

if [[ "${RUN_DATABASE_MIGRATIONS:-false}" == true ]]; then
    su -s /bin/sh www-data -c 'php artisan migrate --force'
fi

children=()
trap 'if (( ${#children[@]} )); then kill "${children[@]}" 2>/dev/null || true; fi' EXIT
trap 'exit 143' TERM
trap 'exit 130' INT

if [[ "${PRIVATE_MESSAGING_REALTIME_ENABLED:-false}" == true ]]; then
    : "${REVERB_APP_ID:?Set REVERB_APP_ID}"
    : "${REVERB_APP_KEY:?Set REVERB_APP_KEY}"
    : "${REVERB_APP_SECRET:?Set REVERB_APP_SECRET}"

    # Render terminates TLS. Apache proxies WebSocket upgrades to Reverb.
    export REVERB_HOST=127.0.0.1 REVERB_PORT=8080 REVERB_SCHEME=http
    export BROADCAST_CONNECTION=reverb
    su -s /bin/sh www-data -c 'exec php artisan reverb:start --host=127.0.0.1 --port=8080' &
    children+=("$!")
fi

if [[ "${PUSH_NOTIFICATIONS_ENABLED:-false}" == true ]]; then
    if [[ "${IN_APP_NOTIFICATIONS_ENABLED:-false}" == true && -n "${FIREBASE_PROJECT_ID:-}" && -n "${FIREBASE_CREDENTIALS_PATH:-}" ]] &&
        su -s /bin/sh www-data -c 'test -r "$FIREBASE_CREDENTIALS_PATH"'; then
        su -s /bin/sh www-data -c 'exec php artisan queue:work database --queue=push-notifications --sleep=3 --timeout=75 --tries=4' &
        children+=("$!")
    else
        echo 'Push worker skipped: verify in-app notifications and Firebase secret file access.' >&2
    fi
fi

if (( ${#children[@]} == 0 )); then
    exec apache2-foreground
fi

apache2-foreground &
children+=("$!")
wait -n "${children[@]}"
