#!/bin/sh
set -eu

# Least-privilege startup bootstrap:
# On Railway, newly mounted Volumes (e.g. /data/rt03-private) can arrive owned by root:root.
# When invoked as root, initialize ONLY the configured private volume root with 0750
# www-data:www-data ownership (never chmod 777), then IMMEDIATELY drop privileges via
# setpriv before executing ANY PHP/Artisan command or FrankenPHP.
if [ "$(id -u)" -eq 0 ]; then
    if [ "${RT03_RUNTIME_MODE:-demo}" = "production" ] && [ "${RT03_PRIVATE_DISK:-local}" = "local" ] && [ -n "${RT03_PRIVATE_STORAGE_ROOT:-}" ]; then
        case "$RT03_PRIVATE_STORAGE_ROOT" in
            /app|/app/*|/tmp|/tmp/*|/var/tmp|/var/tmp/*)
                # Let panitia:preflight-storage reject ephemeral paths cleanly.
                ;;
            *)
                mkdir -p "$RT03_PRIVATE_STORAGE_ROOT"
                chown www-data:www-data "$RT03_PRIVATE_STORAGE_ROOT"
                chmod 0750 "$RT03_PRIVATE_STORAGE_ROOT"
                ;;
        esac
    fi
    chown -R www-data:www-data /app/storage /app/bootstrap/cache /config /data 2>/dev/null || true
    exec setpriv --reuid=www-data --regid=www-data --init-groups -- /bin/sh "$0" "$@"
fi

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

    # Fail-closed persistent private storage preflight runs strictly as www-data.
    PREFLIGHT_FLAGS=""
    if [ "${RT03_PRIVATE_DISK:-local}" = "local" ] && [ "${RT03_REQUIRE_VOLUME_MOUNT:-true}" = "true" ]; then
        PREFLIGHT_FLAGS="--require-mount"
    fi
    php artisan panitia:preflight-storage $PREFLIGHT_FLAGS --no-interaction

    # Bounded database readiness wait on container boot (handles Railway Free MySQL waking ~5-7s after app).
    # Transient sleeping timeouts exit 0 with a warning so runtime 503 middleware can serve warming requests;
    # permanent configuration errors (e.g. Access denied / Unknown database) throw and fail closed immediately.
    DB_BOOT_WAIT="${RT03_DB_BOOT_WAIT_SECONDS:-20}"
    php -r '
        $max = max(1, (int) ($argv[1] ?? 20));
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $res = App\Support\DatabaseReadiness::waitUntilReady($max * 1000);
        if (!$res["ready"]) {
            fwrite(STDERR, "PANITIA HUB warning: database not yet ready after " . $res["elapsed_ms"] . "ms boot wait (budget {$max}s); runtime 503 readiness middleware will handle warming requests.\n");
        }
    ' "$DB_BOOT_WAIT"

    # Production never runs db:seed, migrate:fresh, or reset commands automatically.
    if [ "${RT03_AUTO_MIGRATE:-false}" = "true" ]; then
        php artisan migrate --force --no-interaction
    fi

    php artisan config:cache --no-interaction
    php artisan route:cache --no-interaction
    php artisan view:cache --no-interaction

    echo "PANITIA HUB RT03 starting as $(id -un) in persistent ${APP_ENV} mode (DB=${DB_CONNECTION}, disk=${RT03_PRIVATE_DISK:-local})."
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

echo "RT03 preview is running as $(id -un) with RESETTABLE sample structure only. Never enter real resident or finance data."
exec frankenphp run --config /etc/caddy/Caddyfile
