#!/bin/bash
set -Eeuo pipefail
umask 0027
cd /app

PORT="${PORT:-10000}"
if [[ ! "$PORT" =~ ^[0-9]{1,5}$ ]] || (( 10#$PORT < 1 || 10#$PORT > 65535 )); then
    echo 'ERROR: PORT must be an integer between 1 and 65535.' >&2
    exit 1
fi
PORT="$((10#$PORT))"
export PORT

PHP_FPM_MAX_CHILDREN="${PHP_FPM_MAX_CHILDREN:-2}"
if [[ ! "$PHP_FPM_MAX_CHILDREN" =~ ^[0-9]{1,2}$ ]] || (( 10#$PHP_FPM_MAX_CHILDREN < 1 || 10#$PHP_FPM_MAX_CHILDREN > 32 )); then
    echo 'ERROR: PHP_FPM_MAX_CHILDREN must be an integer between 1 and 32.' >&2
    exit 1
fi
PHP_FPM_MAX_CHILDREN="$((10#$PHP_FPM_MAX_CHILDREN))"
export PHP_FPM_MAX_CHILDREN

# Secrets are injected at runtime. Never print environment variables or generate keys.
if [[ -z "${APP_KEY:-}" ]]; then
    echo 'ERROR: Supply the existing APP_KEY as a runtime secret.' >&2
    exit 1
fi
debug_value="${APP_DEBUG:-false}"
case "${debug_value,,}" in
    false|0|no|off|'(false)') ;;
    *)
        echo 'ERROR: APP_DEBUG must be false for this production image.' >&2
        exit 1
        ;;
esac

mkdir -p storage/app/public storage/app/private storage/app/firebase \
    storage/framework/cache/data storage/framework/sessions storage/framework/views \
    storage/logs bootstrap/cache
chown -R www-data:www-data storage/framework storage/logs bootstrap/cache storage/app/public storage/app/private
chmod -R u=rwX,g=rwX,o= storage/framework storage/logs bootstrap/cache storage/app/public storage/app/private
chown www-data:www-data storage storage/app storage/app/public storage/app/private storage/app/firebase
chmod 0770 storage storage/app storage/app/public storage/app/private storage/app/firebase

if [[ -n "${FIREBASE_CREDENTIALS:-}" ]]; then
    if ! test -f "$FIREBASE_CREDENTIALS" || ! test -r "$FIREBASE_CREDENTIALS"; then
        echo 'ERROR: Firebase secret missing or unreadable by root.' >&2
        exit 1
    fi
    if ! gosu www-data test -r "$FIREBASE_CREDENTIALS"; then
        install -d -o root -g www-data -m 0750 /run/openbeauty-secrets
        install -o root -g www-data -m 0440 "$FIREBASE_CREDENTIALS" /run/openbeauty-secrets/firebase-service-account.json
        export FIREBASE_CREDENTIALS=/run/openbeauty-secrets/firebase-service-account.json
    fi
    if ! gosu www-data test -f "$FIREBASE_CREDENTIALS" || ! gosu www-data test -r "$FIREBASE_CREDENTIALS"; then
        echo 'ERROR: The configured Firebase secret file must be a regular file readable by www-data.' >&2
        exit 1
    fi
fi

if [[ -L public/storage ]]; then
    if [[ "$(readlink -f public/storage)" != /app/storage/app/public ]]; then
        echo 'ERROR: public/storage points outside the expected public upload directory.' >&2
        exit 1
    fi
elif [[ -e public/storage ]]; then
    echo 'ERROR: public/storage already exists and is not the expected symbolic link.' >&2
    exit 1
else
    ln -s /app/storage/app/public public/storage
fi

# Cache only after runtime environment injection. This writes local files only.
# Deliberately no migrations, key generation, cache:clear, or external API calls.
gosu www-data php artisan config:cache --no-interaction
sed "s/__PORT__/$PORT/g" /app/docker/nginx.conf > /etc/nginx/nginx.conf
nginx -t
php-fpm --test

fpm_pid=''
nginx_pid=''
shutdown() {
    trap - TERM INT QUIT
    [[ -z "$nginx_pid" ]] || kill -QUIT "$nginx_pid" 2>/dev/null || true
    [[ -z "$fpm_pid" ]] || kill -QUIT "$fpm_pid" 2>/dev/null || true
    wait 2>/dev/null || true
}
trap 'shutdown; exit 0' TERM INT QUIT

# Fix16: explicitly enabled production migrations.
if [[ "${OPENBEAUTY_RUN_MIGRATIONS:-false}" == "true" ]]; then
    echo '[Fix16] Running pending database migrations'
    gosu www-data php artisan migrate --force || {
        echo '[Fix16] Migration failed' >&2
        exit 1
    }
    echo '[Fix16] Database migrations completed'
fi

php-fpm --nodaemonize &
fpm_pid=$!
nginx -g 'daemon off;' &
nginx_pid=$!

# Exit if either master stops, including an unexpected clean exit. tini reaps orphans.
set +e
wait -n "$fpm_pid" "$nginx_pid"
status=$?
set -e
shutdown
if [[ "$status" -eq 0 ]]; then
    status=1
fi
exit "$status"
