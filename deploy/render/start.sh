#!/usr/bin/env bash
set -eu

if [[ "${RUN_DATABASE_MIGRATIONS:-false}" == true ]]; then
    su -s /bin/sh www-data -c 'php artisan migrate --force'
fi

children=()
push_secret_dir=
cleanup() {
    if (( ${#children[@]} )); then kill "${children[@]}" 2>/dev/null || true; fi
    if [[ -n "$push_secret_dir" ]]; then
        rm -f -- "$push_secret_dir/service-account.json"
        rmdir -- "$push_secret_dir"
    fi
}
trap cleanup EXIT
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

prepare_push_secret() {
    if su -s /bin/sh www-data -c 'test -f "$FIREBASE_CREDENTIALS_PATH" && test -r "$FIREBASE_CREDENTIALS_PATH"'; then
        return 0
    fi
    [[ -r "$FIREBASE_CREDENTIALS_PATH" ]] || return 1
    push_secret_dir=$(mktemp -d /tmp/gistkora-push.XXXXXXXX) || return 1
    install -o www-data -g www-data -m 0400 -- "$FIREBASE_CREDENTIALS_PATH" "$push_secret_dir/service-account.json" || return 1
    chgrp www-data "$push_secret_dir" && chmod 0710 "$push_secret_dir" || return 1
    export FIREBASE_CREDENTIALS_PATH="$push_secret_dir/service-account.json"
    su -s /bin/sh www-data -c 'test -r "$FIREBASE_CREDENTIALS_PATH"'
}

if [[ "${PUSH_NOTIFICATIONS_ENABLED:-false}" == true ]]; then
    if [[ "${IN_APP_NOTIFICATIONS_ENABLED:-false}" != true ]]; then
        echo 'Push worker skipped: IN_APP_NOTIFICATIONS_ENABLED must be true.' >&2
    elif [[ -z "${FIREBASE_PROJECT_ID:-}" || -z "${FIREBASE_CREDENTIALS_PATH:-}" ]]; then
        echo 'Push worker skipped: set FIREBASE_PROJECT_ID and FIREBASE_CREDENTIALS_PATH.' >&2
    elif [[ ! -f "$FIREBASE_CREDENTIALS_PATH" ]]; then
        echo 'Push worker skipped: the configured Firebase secret file was not found.' >&2
    elif ! prepare_push_secret; then
        echo 'Push worker skipped: the Firebase secret file must be readable by www-data.' >&2
    else
        echo 'Starting database push-notifications worker.'
        su -s /bin/sh www-data -c 'exec php artisan queue:work database --queue=push-notifications --sleep=3 --timeout=75 --tries=4' &
        children+=("$!")
    fi
fi

if (( ${#children[@]} == 0 )); then
    exec apache2-foreground
fi

apache2-foreground &
children+=("$!")
wait -n "${children[@]}"
