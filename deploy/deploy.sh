#!/usr/bin/env bash
#
# TSP App production deploy (run on the VPS from anywhere: it cds to the repo root).
#
#   deploy/deploy.sh
#
# Safety rails, in order:
#   - refuses to run if any DB_* variable is set in the shell (it would override .env)
#   - clears Laravel's config cache first (a stale bootstrap/cache/config.php once
#     pointed production at the wrong database)
#   - asks the database server which database it is connected to and aborts unless
#     it is .env's DB_DATABASE (checked again right before migrating)
#   - mysqldump backup with .env credentials; aborts on an empty or broken dump
#   - shows the pending migrations and asks before running them
#
# Options (environment): BACKUP_DIR (default: ~/tsp-backups, outside the web root)
set -Eeuo pipefail

cd "$(dirname "$0")/.."
APP_DIR=$(pwd)

say()  { printf '\n\033[1m==> %s\033[0m\n' "$*"; }

MAINTENANCE=0
MIGRATING=0
# Leave maintenance mode only if nothing touched the database yet.
cleanup_maintenance() {
    if [ "$MAINTENANCE" = 1 ] && [ "$MIGRATING" = 0 ]; then
        printf '\033[33mNothing was migrated: bringing the site back up.\033[0m\n' >&2
        php artisan up || true
    elif [ "$MAINTENANCE" = 1 ]; then
        printf '\033[31mThe site is STILL IN MAINTENANCE MODE (migrations ran or were running).\n' >&2
        printf 'Investigate, restore from the backup if needed, then run: php artisan up\033[0m\n' >&2
    fi
}
fail() {
    printf '\n\033[31mABORT: %s\033[0m\n' "$*" >&2
    cleanup_maintenance
    exit 1
}
on_error() {
    local code=$?
    printf '\n\033[31mA command failed (exit %s) at line %s.\033[0m\n' "$code" "${BASH_LINENO[0]}" >&2
    cleanup_maintenance
    exit "$code"
}
trap on_error ERR

# --- 1. Environment ----------------------------------------------------------------
say "Checking the shell environment"
if compgen -e | grep -q '^DB_'; then
    compgen -e | grep '^DB_' | sed 's/^/    set: /' >&2
    fail "DB_* variables are set in this shell and would override .env. Unset them (unset DB_HOST ...) and re-run."
fi
[ -f .env ] || fail "No .env in $APP_DIR"
if [ "$(id -u)" = 0 ]; then
    echo "    warning: running as root; files written by artisan/composer will be owned by root."
fi

# Read one key from .env without sourcing it (strips quotes and CR).
env_get() {
    local line
    line=$(grep -E "^[[:space:]]*$1=" .env | tail -n 1 || true)
    line=${line#*=}
    line=${line%$'\r'}
    line=${line%\"}; line=${line#\"}
    line=${line%\'}; line=${line#\'}
    printf '%s' "$line"
}

DB_NAME=$(env_get DB_DATABASE)
DB_HOST_ENV=$(env_get DB_HOST)
DB_PORT_ENV=$(env_get DB_PORT)
DB_USER_ENV=$(env_get DB_USERNAME)
DB_PASS_ENV=$(env_get DB_PASSWORD)
APP_URL_ENV=$(env_get APP_URL)
[ -n "$DB_NAME" ] || fail ".env has no DB_DATABASE"
[ -n "$APP_URL_ENV" ] || fail ".env has no APP_URL (needed for the smoke tests)"
echo "    .env database: $DB_NAME   app: $APP_URL_ENV"

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    git status --short --untracked-files=no >&2
    fail "The working tree has local changes; commit or discard them before deploying."
fi

# --- 2. Config cache and database identity ------------------------------------------
say "Clearing the config cache"
php artisan config:clear

connected_db() {
    php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo Illuminate\Support\Facades\DB::selectOne("select database() as d")->d;'
}

check_db() {
    local actual
    actual=$(connected_db) || fail "Could not connect to the database"
    echo "    connected to database: $actual"
    [ "$actual" = "$DB_NAME" ] || fail "Laravel is connected to '$actual' but .env says DB_DATABASE=$DB_NAME"
}
say "Checking which database Laravel connects to"
check_db

# --- 3. Backup ------------------------------------------------------------------------
BACKUP_DIR=${BACKUP_DIR:-$HOME/tsp-backups}
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
STAMP=$(date +%Y%m%d-%H%M%S)
BACKUP="$BACKUP_DIR/$DB_NAME-$STAMP.sql"

say "Backing up $DB_NAME to $BACKUP.gz"
CNF=$(mktemp)
chmod 600 "$CNF"
trap 'rm -f "$CNF"' EXIT
{
    echo "[client]"
    echo "user=$DB_USER_ENV"
    echo "password=$DB_PASS_ENV"
    echo "host=${DB_HOST_ENV:-127.0.0.1}"
    echo "port=${DB_PORT_ENV:-3306}"
} > "$CNF"

mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --routines --triggers --no-tablespaces \
    "$DB_NAME" > "$BACKUP"
[ -s "$BACKUP" ] || { rm -f "$BACKUP"; fail "The backup is empty (0 bytes)"; }
tail -n 1 "$BACKUP" | grep -q 'Dump completed' || fail "The backup looks incomplete (no 'Dump completed' line): $BACKUP"
gzip "$BACKUP"
gzip -t "$BACKUP.gz" || fail "The compressed backup is corrupt: $BACKUP.gz"
echo "    $(du -h "$BACKUP.gz" | cut -f1)  $BACKUP.gz"

# --- 4. Code ------------------------------------------------------------------------
say "Maintenance mode"
php artisan down --retry=60
MAINTENANCE=1

say "Pulling the latest code"
git pull --ff-only

say "Installing PHP dependencies"
composer install --no-dev --optimize-autoloader --no-interaction

php artisan config:clear
say "Re-checking the database after the update"
check_db

# --- 5. Migrations -------------------------------------------------------------------
say "Pending migrations"
STATUS=$(php artisan migrate:status --no-ansi)
PENDING=$(printf '%s\n' "$STATUS" | grep -i 'pending' || true)
if [ -z "$PENDING" ]; then
    echo "    none"
else
    printf '%s\n' "$PENDING"
    [ -t 0 ] || [ -r /dev/tty ] || fail "Migrations are pending and there is no terminal to confirm them"
    read -r -p "Run these $(printf '%s\n' "$PENDING" | wc -l | tr -d ' ') migration(s) on '$DB_NAME'? Type yes to continue: " ANSWER < /dev/tty
    [ "$ANSWER" = "yes" ] || fail "Migrations not confirmed; nothing was migrated."
    MIGRATING=1
    php artisan migrate --force
fi
MIGRATING=1

# --- 6. Caches, workers, up ----------------------------------------------------------
say "Rebuilding caches"
php artisan config:cache
php artisan route:cache
php artisan view:cache

say "Restarting queue workers"
php artisan queue:restart

php artisan up
MAINTENANCE=0
trap - ERR

# --- 7. Smoke tests ------------------------------------------------------------------
say "Smoke tests against $APP_URL_ENV"
SMOKE_FAILED=0
expect_status() {
    local want=$1 label=$2; shift 2
    local got
    got=$(curl -sS -o /dev/null -w '%{http_code}' "$@" || echo "000")
    if [ "$got" = "$want" ]; then
        echo "    ok    $label -> $got"
    else
        echo "    FAIL  $label -> $got (expected $want)" >&2
        SMOKE_FAILED=1
    fi
}
expect_status 404 "GET /register" "$APP_URL_ENV/register"
expect_status 401 "POST /api/deriveTSP (no token)" -X POST -H 'Accept: application/json' "$APP_URL_ENV/api/deriveTSP"

if [ "$SMOKE_FAILED" = 1 ]; then
    fail "Deployed, but smoke tests failed (the site is up). Backup: $BACKUP.gz"
fi

say "Deployed. Backup: $BACKUP.gz"
