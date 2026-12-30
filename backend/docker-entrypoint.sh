#!/bin/sh
set -e

# Several services share this image (backend/Octane, reverb, queue, mqtt,
# modbus). Only the PRIMARY app server (Octane) may run migrations/seeders —
# otherwise every sidecar races the same migrate against the same database on a
# fresh `docker compose up`, producing "duplicate table / column already exists"
# errors. Detect the primary by its command.
case "$*" in
    *octane:start*) IS_PRIMARY=1 ;;
    *) IS_PRIMARY=0 ;;
esac

# New logs created by root (including after daily rotation) must remain
# writable by PHP-FPM. Correct old files as well as the volume directories.
if [ "$(id -u)" = "0" ]; then
    mkdir -p storage/app storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache
    chown www-data:www-data storage storage/app
    chmod 2770 storage storage/app
    chown -R www-data:www-data storage/logs storage/framework bootstrap/cache
    find storage/logs storage/framework bootstrap/cache -type d -exec chmod 2770 {} +
    find storage/logs storage/framework bootstrap/cache -type f -exec chmod 0660 {} +
    umask 0007
fi

# ── .env ────────────────────────────────────────────────────────────────────
if [ ! -f .env ]; then
    echo "[OpenMES] Creating .env from .env.example..."
    cp .env.example .env
fi

# No APP_KEY from compose (an install older than the installers writing one, or
# a hand-made compose file): keep ONE key on the storage volume instead of making
# a new one in the image layer on every start. A fresh key per start logged
# everyone out and made every encrypted value (webhook secrets, integration
# credentials) unreadable after each upgrade. Sidecars may start together, so the
# file is created atomically and whoever loses the race reads the winner's key.
if [ -z "$APP_KEY" ]; then
    KEY_FILE=storage/app/.app_key
    if [ ! -s "$KEY_FILE" ]; then
        mkdir -p storage/app
        TMP_KEY="$(mktemp "$KEY_FILE.XXXXXX")"
        echo "base64:$(php -r 'echo base64_encode(random_bytes(32));')" > "$TMP_KEY"
        chmod 600 "$TMP_KEY"
        # ln fails when another container got there first — then keep theirs,
        # unless what is there is empty.
        if ! ln "$TMP_KEY" "$KEY_FILE" 2>/dev/null && [ ! -s "$KEY_FILE" ]; then
            mv -f "$TMP_KEY" "$KEY_FILE"
        fi
        rm -f "$TMP_KEY"
        echo "[OpenMES] No APP_KEY in the environment — generated one and kept it in $KEY_FILE."
        echo "[OpenMES] Put the same value as APP_KEY in the .env next to docker-compose.yml to share it with every service."
    fi
    APP_KEY="$(cat "$KEY_FILE")"
    export APP_KEY
fi

# ── Sync Docker Compose env vars into .env ──────────────────────────────────
# Read values exclusively from the environment. Quote for phpdotenv itself,
# including literal dollars, quotes and backslashes. Never use a secret as a
# command argument or as replacement syntax.
php -r '
    $names = [
        "APP_KEY", "APP_ENV", "APP_DEBUG", "APP_URL", "APP_TIMEZONE", "APP_LOCALE", "APP_FALLBACK_LOCALE",
        "LOG_CHANNEL", "LOG_STACK", "LOG_DAILY_DAYS", "LOG_LEVEL", "SESSION_PATH", "OPENMES_TELEMETRY", "QUEUE_CONNECTION",
        "SESSION_SECURE_COOKIE", "OCTANE_HTTPS", "OCTANE_MAX_EXECUTION_TIME", "TRUSTED_PROXIES", "APP_UPDATE_CHECK_ENABLED", "ZPL_CJK_FONT",
        "DB_CONNECTION", "DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD",
        "BROADCAST_CONNECTION", "REVERB_APP_ID", "REVERB_APP_KEY", "REVERB_APP_SECRET", "REVERB_HOST",
        "REVERB_PORT", "REVERB_SCHEME", "REVERB_SERVER_HOST", "REVERB_SERVER_PORT", "REVERB_ALLOWED_ORIGINS",
    ];
    $lines = file(".env", FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        exit(1);
    }
    foreach ($names as $name) {
        $value = getenv($name);
        if ($value === false || ($value === "" && !in_array($name, ["TRUSTED_PROXIES", "REVERB_ALLOWED_ORIGINS"], true))) {
            continue;
        }
        $entry = $name."=\"".addcslashes($value, "\\\"\$\n\r\t")."\"";
        $found = false;
        foreach ($lines as $index => $line) {
            if (str_starts_with($line, $name."=")) {
                $lines[$index] = $entry;
                $found = true;
            }
        }
        if (!$found) {
            $lines[] = $entry;
        }
    }
    $contents = implode("\n", $lines)."\n";
    if (file_put_contents(".env", $contents, LOCK_EX) !== strlen($contents)) {
        exit(1);
    }
'
if [ "$(id -u)" = "0" ]; then
    chgrp www-data .env
    chmod 0640 .env
fi

# ── Clear stale bootstrap cache ─────────────────────────────────────────────
# bootstrap/cache is a persisted volume, so on an upgrade (git pull + rebuild)
# the OLD compiled config/route caches survive into the NEW image. Wipe them by
# file (no DB/artisan needed yet) before anything reads them — including the
# route cache, so a stale route map can't keep serving the previous release's
# middleware (e.g. the old role:Admin /admin group instead of tab.access).
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php \
      bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/route.php
php artisan package:discover --ansi 2>/dev/null || true

# ── Modules installed through the panel ─────────────────────────────────────
# modules/ and public/modules/ are part of the image layer, so a recreated
# container (any image upgrade) starts without the modules an administrator
# installed, while the database still lists them as enabled. Their archives
# are kept on the storage volume; put them back and republish the frontend of
# every enabled module. Every container needs the module code (queue jobs,
# listeners), so this is not limited to the primary. Never fatal.
php artisan modules:restore --publish || echo "[OpenMES] Module restore failed — continuing without it."

if [ "$IS_PRIMARY" = "1" ]; then
    # ── Migrations ───────────────────────────────────────────────────────────
    echo "[OpenMES] Running migrations..."
    php artisan migrate --force

    # ── Seeders (idempotent) ─────────────────────────────────────────────────
    # DatabaseSeeder, not a hand-picked subset: it already lists exactly the
    # reference data a usable install needs, and every child upserts, so running
    # it on each start is safe. Naming three of the eight here is what left a
    # fresh install with no scrap reasons (the operator's "report scrap" picker
    # was empty), no downtime reasons, no material types and no label templates.
    echo "[OpenMES] Running seeders..."
    php artisan db:seed --class=DatabaseSeeder --force

    # Reset the Spatie permission cache so the freshly-seeded roles/permissions
    # are authoritative. Without this an upgrade can keep serving a stale cached
    # map (the cache store lives in the persisted DB), which surfaces as bogus
    # 403 "user does not have the right roles" even for the admin.
    php artisan permission:cache-reset 2>/dev/null || true

    # ── Default admin (only if no users exist) ───────────────────────────────
    # Export so the tinker subprocess can read them with getenv() — values are
    # NOT interpolated into the PHP string (a password with quotes/backslashes
    # would otherwise break the --execute snippet), and the password is never
    # echoed to the logs.
    export ADMIN_USERNAME="${ADMIN_USERNAME:-admin}"
    export ADMIN_EMAIL="${ADMIN_EMAIL:-admin@openmmes.local}"
    export ADMIN_PASSWORD="${ADMIN_PASSWORD:-Admin1234!}"

    USER_COUNT=$(php artisan tinker --execute="echo \App\Models\User::count();" 2>/dev/null | tail -n1 | tr -d '[:space:]')

    FRESH_INSTALL=0
    if [ "$USER_COUNT" = "0" ]; then
        FRESH_INSTALL=1
        echo "[OpenMES] Creating admin account (username: ${ADMIN_USERNAME})..."
        php artisan tinker --execute="
            \$u = \App\Models\User::create([
                'name'                  => 'Administrator',
                'username'              => getenv('ADMIN_USERNAME'),
                'email'                 => getenv('ADMIN_EMAIL'),
                'password'              => bcrypt(getenv('ADMIN_PASSWORD')),
                'force_password_change' => false,
                'email_verified_at'     => now(),
            ]);
            \$u->assignRole('Admin');
        "
        echo ""
        echo "╔══════════════════════════════════════════╗"
        echo "║            OpenMES — admin               ║"
        echo "║                                          ║"
        echo "║  URL:      ${APP_URL:-http://localhost}"
        echo "║  Login:    ${ADMIN_USERNAME}"
        echo "║  Password: (the ADMIN_PASSWORD you configured)"
        echo "║                                          ║"
        echo "╚══════════════════════════════════════════╝"
        echo ""
    else
        echo "[OpenMES] Admin already exists, skipping default user creation."
    fi

    # ── Anonymous usage reports ──────────────────────────────────────────────
    # A new install only opts in on an explicit true. Never change an
    # installed database just because a container was recreated.
    if [ ! -f storage/installed ]; then
        case "$(printf '%s' "${OPENMES_TELEMETRY:-}" | tr '[:upper:]' '[:lower:]')" in
            true) export TELEMETRY_CHOICE=true ;;
            "")
                if [ "$FRESH_INSTALL" = "1" ]; then
                    export TELEMETRY_CHOICE=false
                else
                    export TELEMETRY_CHOICE=""
                fi ;;
            *)                   export TELEMETRY_CHOICE=false ;;
        esac
        if [ -n "${TELEMETRY_CHOICE}" ]; then
            echo "[OpenMES] Recording usage-report choice: ${TELEMETRY_CHOICE}"
            # Read through getenv rather than interpolated, like the admin block above.
            php artisan tinker --execute="
                \App\Support\TelemetrySettings::put(
                    \App\Support\TelemetrySettings::SETTING_KEY,
                    getenv('TELEMETRY_CHOICE') === 'true',
                );
            " || echo "[OpenMES] Could not record the usage-report choice; reporting stays off."
            if [ "${TELEMETRY_CHOICE}" = "true" ]; then
                echo "[OpenMES] Anonymous usage reports are ON. Switch them off in Settings -> System -> Usage reporting, or set OPENMES_TELEMETRY=false."
            fi
        fi
    fi

    # ── Mark as installed (skip web installer) ───────────────────────────────
    if [ ! -f storage/installed ]; then
        echo "[OpenMES] Marking application as installed..."
        date '+%Y-%m-%d %H:%M:%S' > storage/installed
    fi
else
    echo "[OpenMES] Sidecar container ($*) — skipping migrations/seeders (handled by the primary)."
fi

# ── Cache ────────────────────────────────────────────────────────────────────
php artisan config:cache
php artisan route:cache
php artisan view:cache

# ── Background workers (primary only) ───────────────────────────────────────
# Check existing files before each start. Keep rotating while schedule:work
# stays alive, without leaving a writer attached to the renamed file.
WORKER_LOG_LIMIT=$((20 * 1024 * 1024))
rotate_worker_log() {
    mv -f "$1" "$1.1"
    : > "$1"
}

prepare_worker_log() {
    : >> "$1"
    if [ "$(wc -c < "$1")" -gt "$WORKER_LOG_LIMIT" ]; then
        rotate_worker_log "$1"
    fi
}

write_worker_log() {
    LC_ALL=C
    bytes=$(wc -c < "$1")
    while IFS= read -r line || [ -n "$line" ]; do
        printf '%s\n' "$line" >> "$1"
        bytes=$((bytes + ${#line} + 1))
        if [ "$bytes" -gt "$WORKER_LOG_LIMIT" ]; then
            rotate_worker_log "$1"
            bytes=0
        fi
    done
}

# Keep the PHP PID separate from the log reader. In a pipeline $! would
# identify the reader, so queue:work would never see the shutdown signal.
supervise_worker() {
    stopping=0
    child=
    trap 'stopping=1; if [ -n "$child" ]; then kill -TERM "$child" 2>/dev/null || true; fi' TERM INT QUIT
    while [ "$stopping" = 0 ]; do
        "$@" &
        child=$!
        if [ "$stopping" = 1 ]; then kill -TERM "$child" 2>/dev/null || true; fi
        wait "$child" || true
        if [ "$stopping" = 1 ]; then
            # A trapped signal interrupts wait before the worker finishes its job.
            wait "$child" 2>/dev/null || true
            break
        fi
        child=
        sleep 2
    done
}

if [ "$IS_PRIMARY" != "1" ]; then
    exec "$@"
fi

shutdown() {
    trap '' TERM INT QUIT
    for pid in "$server" "$scheduler" "$queue"; do
        if [ -n "$pid" ]; then kill -TERM "$pid" 2>/dev/null || true; fi
    done
    # Both readers exit on EOF after the last worker closes its pipe.
    wait || true
    rm -f "$pipes/scheduler" "$pipes/queue"
    rmdir "$pipes"
}

pipes=$(mktemp -d)
mkfifo "$pipes/scheduler" "$pipes/queue"
prepare_worker_log storage/logs/scheduler.log
prepare_worker_log storage/logs/queue-worker.log
write_worker_log storage/logs/scheduler.log < "$pipes/scheduler" &
supervise_worker php artisan schedule:work > "$pipes/scheduler" 2>&1 &
scheduler=$!
write_worker_log storage/logs/queue-worker.log < "$pipes/queue" &
supervise_worker php artisan queue:work --sleep=1 --tries=5 --memory=220 --max-time=3600 > "$pipes/queue" 2>&1 &
queue=$!
trap 'shutdown; exit 0' TERM INT QUIT
"$@" &
server=$!
status=0
wait "$server" || status=$?
server=
shutdown
exit "$status"
