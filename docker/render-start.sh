#!/bin/sh
set -eu

if [ -z "${APP_KEY:-}" ] || [ "${APP_DEBUG:-}" != "false" ]; then
    echo >&2 "PANITIA HUB refused to start: APP_KEY is required and APP_DEBUG must be false."
    exit 1
fi

RUNTIME_MODE="${RT03_RUNTIME_MODE:-demo}"

if [ "$RUNTIME_MODE" = "production" ]; then
    # Strict production guards: never allow ephemeral demo mode or SQLite in production.
    if [ "${RT03_DEMO_MODE:-}" = "ephemeral" ]; then
        echo >&2 "PANITIA HUB refused to start: RT03_DEMO_MODE=ephemeral is forbidden in production mode."
        exit 1
    fi
    if [ "${APP_ENV:-}" != "production" ] && [ "${APP_ENV:-}" != "staging" ]; then
        echo >&2 "PANITIA HUB refused to start: production mode requires APP_ENV=production or APP_ENV=staging."
        exit 1
    fi
    case "${DB_CONNECTION:-}" in
        mysql|mariadb|pgsql) ;;
        *)
            echo >&2 "PANITIA HUB refused to start: production mode requires persistent DB_CONNECTION (mysql, mariadb, or pgsql), not '${DB_CONNECTION:-unset}'."
            exit 1
            ;;
    esac

    # Fail-closed persistent private storage preflight (rejects /app, /tmp, unset root,
    # unmounted volumes, unwritable permissions, or incomplete S3/R2 config).
    PREFLIGHT_FLAGS=""
    if [ "${RT03_PRIVATE_DISK:-local}" = "local" ] && [ "${RT03_REQUIRE_VOLUME_MOUNT:-true}" = "true" ]; then
        PREFLIGHT_FLAGS="--require-mount"
    fi
    php artisan panitia:preflight-storage $PREFLIGHT_FLAGS --no-interaction

    # Production never runs db:seed, migrate:fresh, or reset commands automatically.
    if [ "${RT03_AUTO_MIGRATE:-false}" = "true" ]; then
        php artisan migrate --force --no-interaction
    fi

    php artisan config:cache --no-interaction
    php artisan route:cache --no-interaction
    php artisan view:cache --no-interaction

    echo "PANITIA HUB RT03 starting in persistent ${APP_ENV} mode (DB=${DB_CONNECTION}, disk=${RT03_PRIVATE_DISK:-local})."
    exec frankenphp run --config /etc/caddy/Caddyfile
fi

# Ephemeral preview mode (Render Free / Railway Demo):
# Require an explicit preview flag and a fixed disposable SQLite location so
# real committee data cannot be silently stored on a filesystem that disappears.
if [ "${RT03_DEMO_MODE:-}" != "ephemeral" ] || [ "${DB_CONNECTION:-}" != "sqlite" ] || [ "${DB_DATABASE:-}" != "/tmp/rt03-preview.sqlite" ]; then
    echo >&2 "PANITIA HUB refused to start: preview mode requires RT03_DEMO_MODE=ephemeral and disposable SQLite at /tmp/rt03-preview.sqlite (or set RT03_RUNTIME_MODE=production with MySQL/PostgreSQL)."
    exit 1
fi

touch /tmp/rt03-preview.sqlite
php artisan migrate --force --no-interaction
php artisan db:seed --force --no-interaction

echo "RT03 preview is running with RESETTABLE sample structure only. Never enter real resident or finance data."
exec frankenphp run --config /etc/caddy/Caddyfile
