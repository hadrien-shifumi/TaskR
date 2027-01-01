#!/bin/sh
# Preflight checks, run by the entrypoint in every role: unusable
# configurations stop the container here, with a plain message, instead of
# crashing later with an unreadable one.
set -eu

# Every refusal prints the cause first, then the advice lines that fit it.
refuse() {
    cause="$1"
    shift
    {
        echo "TaskR cannot start: $cause."
        for line in "$@"; do
            echo "$line"
        done
    } >&2
    exit 1
}

# BROADCAST_CONNECTION=mercure starts the Mercure hub inside the web
# container, and every token it verifies is signed with MERCURE_JWT_SECRET.
# Left empty, Caddy aborts while provisioning the hub ("subscribers: a JWT
# key or the URL of a JWK Set must be provided"); shorter than the key size
# of HS256 (32 bytes), the application refuses it the first time it
# broadcasts. Whitespace is refused too: read by different dotenv parsers
# across the web and worker roles, it would sign tokens the hub rejects.
if [ "${BROADCAST_CONNECTION:-}" = "mercure" ]; then
    secret="${MERCURE_JWT_SECRET:-}"

    # A shell pattern, not grep: the value is never split into lines, so a
    # newline inside the secret is seen as well.
    case "$secret" in
        '') refuse "MERCURE_JWT_SECRET is missing" \
            "BROADCAST_CONNECTION=mercure starts the Mercure hub, which signs its tokens with this key." \
            "Generate one and set it in your .env:   openssl rand -hex 32" \
            "Real-time updates are optional: BROADCAST_CONNECTION=null starts without the hub." ;;
        *[[:space:][:cntrl:]]*) refuse "MERCURE_JWT_SECRET is malformed: whitespace is not allowed" \
            "BROADCAST_CONNECTION=mercure starts the Mercure hub, which signs its tokens with this key." \
            "Generate one and set it in your .env:   openssl rand -hex 32" \
            "Real-time updates are optional: BROADCAST_CONNECTION=null starts without the hub." ;;
    esac

    [ "${#secret}" -ge 32 ] || refuse "MERCURE_JWT_SECRET is malformed: expected at least 32 characters" \
        "BROADCAST_CONNECTION=mercure starts the Mercure hub, which signs its tokens with this key." \
        "Generate one and set it in your .env:   openssl rand -hex 32" \
        "Real-time updates are optional: BROADCAST_CONNECTION=null starts without the hub."
fi

# The bundled SQLite database is the default connection: when the deployment
# speaks SQLite, the engine extension must be there and the directory that
# hosts the database file must be usable before anything boots. The file
# itself is not required — the entrypoint creates it on a fresh volume.
case "${DB_CONNECTION:-sqlite}" in
    sqlite)
        php -m | grep -qw pdo_sqlite || refuse "the pdo_sqlite PHP extension is missing" \
            "TaskR stores its data in SQLite, which this PHP runtime cannot open." \
            "Rebuild the image, or use one that ships the pdo_sqlite extension."

        database="${DB_DATABASE:-storage/database.sqlite}"
        directory=$(dirname "$database")

        [ -d "$directory" ] || refuse "the database directory does not exist: $directory" \
            "The SQLite database lives inside the storage volume, and its parent directory is missing." \
            "Mount the volume, or create the directory before starting."

        [ -w "$directory" ] || refuse "the database directory is not writable: $directory" \
            "SQLite must create its database file (and its -wal and -shm siblings) there." \
            "Fix the volume's permissions, for instance:   chown -R www-data:www-data storage"

        # The vector engine comes with the image as the sqlite_vector_auto
        # PHP module, registered on every SQLite connection. Absent — or
        # listed, but a connection does not answer — semantic search is
        # degraded, not dead: it falls back to PHP. Never block the start
        # over it. The probe's own errors are dropped: a healthy
        # configuration stays silent.
        if ! php -m | grep -qw sqlite_vector_auto; then
            echo "TaskR warning: the sqlite_vector_auto PHP module is not loaded, semantic search falls back to PHP." >&2
        elif ! php -r 'exit((new Pdo\Sqlite("sqlite::memory:"))->query("SELECT vector_version()")->fetchColumn() === false ? 1 : 0);' > /dev/null 2>&1; then
            echo "TaskR warning: a SQLite connection does not answer vector_version(), semantic search falls back to PHP." >&2
        fi
        ;;
esac
