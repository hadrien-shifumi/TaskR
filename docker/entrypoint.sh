#!/bin/sh
set -e

cd /app

# A stop request during the bootstrap must not wait for the engine's grace
# period: a POSIX shell only handles a signal while it waits for a job, so
# every step runs as a job the script waits for, and the handler ends the
# step in course, then the container. The trap is gone with the final exec:
# the application's own handlers take over.
BOOTSTRAP_PID=
on_stop() {
    if [ -n "$BOOTSTRAP_PID" ]; then
        kill -TERM "$BOOTSTRAP_PID" 2> /dev/null
    fi
    exit 143
}
trap on_stop TERM INT

step() {
    "$@" &
    BOOTSTRAP_PID=$!
    wait "$BOOTSTRAP_PID"
    status=$?
    BOOTSTRAP_PID=
    return $status
}

# Unusable configurations stop here, with a plain message: before anything
# touches the storage or waits for the database.
step /usr/local/bin/preflight.sh

# Storage skeleton and permissions: a mounted volume may start out empty,
# or arrive with its ownership reset. POSIX sh (dash here) has no brace
# expansion, so every directory is spelled out.
mkdir -p \
    storage/framework/cache/data \
    storage/framework/cache/locks \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs \
    storage/app/private \
    storage/app/public \
    bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

# The application decides what this container does before its command —
# which database to wait for or to prepare, whether to migrate, which
# processes to supervise, which defaults to export — from the environment
# and from the command itself. The script only executes it, one KEY=value
# line at a time; no eval. The command follows `--`: its own options are
# its own.
PLAN_FILE=$(mktemp)
step php artisan taskr:boot-plan -- "$@" > "$PLAN_FILE"
WAIT_FOR_DATABASE=
PREPARE_DATABASE=
RUN_MIGRATIONS=0
SUPERVISE=0
while IFS='=' read -r key value; do
    case "$key" in
        EXPORT_*) export "${key#EXPORT_}=$value" ;;
        WAIT_FOR_DATABASE) WAIT_FOR_DATABASE=$value ;;
        PREPARE_DATABASE) PREPARE_DATABASE=$value ;;
        RUN_MIGRATIONS) RUN_MIGRATIONS=$value ;;
        SUPERVISE) SUPERVISE=$value ;;
    esac
done < "$PLAN_FILE"
rm -f "$PLAN_FILE"

# SQLite: the database file exists before the first command touches it
# (an existing one is left intact). Nothing to wait for.
if [ -n "$PREPARE_DATABASE" ]; then
    step php artisan taskr:prepare-database "$PREPARE_DATABASE"
fi

# PostgreSQL: wait for the configured connection, as the split deployment
# always did.
if [ -n "$WAIT_FOR_DATABASE" ]; then
    echo "Waiting for database…"
    ATTEMPTS=0
    until step php artisan db:monitor --databases="$WAIT_FOR_DATABASE" > /dev/null 2>&1; do
        ATTEMPTS=$((ATTEMPTS + 1))
        if [ "$ATTEMPTS" -ge 30 ]; then
            echo "Database not reachable after 30 attempts, aborting." >&2
            exit 1
        fi
        step sleep 2
    done
fi

# One-time boot tasks: the migrations when the plan asks for them.
# No --isolated: the cache-lock table does not exist yet on a fresh database.
if [ "$RUN_MIGRATIONS" = "1" ]; then
    step php artisan migrate --force
fi

# Cache configuration for the worker processes.
step php artisan config:cache
step php artisan route:cache
step php artisan view:cache
step php artisan event:cache

# Single container (SQLite): the supervisor runs the web server, the queue
# worker and the scheduler, and this process becomes PID 1 — the one
# `docker stop` signals. Split deployment (PostgreSQL): the container
# command itself, unchanged.
if [ "$SUPERVISE" = "1" ]; then
    exec php artisan taskr:supervise -- "$@"
fi

exec "$@"
