#!/usr/bin/env bash
#
# Smoke-tests a TaskR image and fails unless it comes up healthy. Runs on pull
# requests (docker.yml) and before a release is pushed (release.yml): v0.4.0
# shipped an image that could not start, because images were only ever pushed.
#
#   .github/scripts/smoke-test-image.sh <image>
#
# Three parts. Octane alone comes first, entrypoint bypassed (no database
# needed), so that an image which cannot start reports its own error:
#   1. The Caddyfile and its Mercure hub, clean startup logs, the Mercure
#      preflight, and what the image contains.
#   2. The SQLite quick start, verbatim from .env.example: one container,
#      migrations at boot, the supervisor's three roles, a first account
#      registered over HTTP, a page vectorized by the embedded worker and
#      ranked by the native engine, a Mercure publication received by a
#      subscriber, and persistence across a down/up.
#   3. The PostgreSQL stack, from docker-compose.yml with the bundled mode
#      switched on explicitly: entrypoint, migrations at boot, both
#      healthchecks, persistence across a down/up, and an update published
#      by the worker reaching a subscriber through the hub.
#
# Needs docker (compose 2.24+), curl and openssl. SMOKE_PLATFORM=linux/amd64
# tests an architecture other than the host's (emulated).

set -euo pipefail

image="${1:?usage: smoke-test-image.sh <image>}"
here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
name="taskr-smoke-$$"
stack=""
platform="${SMOKE_PLATFORM:-}"

fail() {
    echo "::error::$*" >&2
    exit 1
}

step() {
    echo "::group::$*"
}

# `${arr[@]+…}`: an empty array is not an unbound variable under `set -u`
# on bash 3.2 (macOS).
platform_args=()
if [ -n "$platform" ]; then
    platform_args=(--platform "$platform")
    export DOCKER_DEFAULT_PLATFORM="$platform"
fi

run() {
    docker run ${platform_args[@]+"${platform_args[@]}"} "$@"
}

compose() {
    docker compose --project-name "$name" --project-directory "$stack" --env-file "$stack/.env" \
        --file "$stack/docker-compose.yml" --file "$here/smoke-test.compose.yml" "$@"
}

cleanup() {
    docker rm --force "$name-mercure" "$name-plain" >/dev/null 2>&1 || true
    if [ -n "$stack" ]; then
        compose down --volumes --remove-orphans >/dev/null 2>&1 || true
        # The entrypoint chowns the storage bind mount to www-data: only a
        # container (root) can remove what it created on a Linux host.
        run --rm --volume "$stack:/stack" --entrypoint sh "$image" -c 'rm -rf /stack/.[!.]* /stack/*' >/dev/null 2>&1 || true
        rm -rf "$stack" >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

http_code() {
    curl --silent --output /dev/null --write-out '%{http_code}' --max-time 15 "$1"
}

expect_status() { # <url> <expected code> <label>
    local code
    code="$(http_code "$1")"
    [ "$code" = "$2" ] || fail "$3: expected HTTP $2, got $code ($1)"
}

expect_message() { # <output> <text>
    grep --quiet --fixed-strings "$2" <<<"$1" || fail "the message does not mention '$2': $1"
}

wait_for_healthy() { # <container> <seconds>
    local started=$SECONDS deadline=$((SECONDS + $2)) status="?"
    while [ "$SECONDS" -lt "$deadline" ]; do
        status="$(docker inspect --format '{{.State.Status}}/{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$1")"
        case "$status" in
            running/healthy) return 0 ;;
            exited/* | dead/*) break ;;
        esac
        sleep 2
    done
    echo "--- $1 is '$status' after $((SECONDS - started))s; logs:" >&2
    docker logs "$1" 2>&1 | tail -n 60 >&2
    return 1
}

address_of() { # <container> → where the host can reach its published 8080
    local published
    published="$(docker port "$1" 8080/tcp | head -n 1)"
    echo "${published/0.0.0.0/127.0.0.1}"
}

# Octane alone: the entrypoint is bypassed on purpose, it waits for a
# database. The healthcheck is the compose file's.
start_octane() { # <container> [--env KEY=VALUE …]
    local container="$1"
    shift
    run --detach --name "$container" \
        --publish '127.0.0.1::8080' \
        --health-cmd='php artisan octane:status >/dev/null 2>&1 || exit 1' \
        --health-interval=2s --health-timeout=10s --health-retries=30 --health-start-period=5s \
        --env APP_ENV=production --env "APP_KEY=$app_key" --env APP_URL=http://localhost:8080 \
        --env CACHE_STORE=array --env SESSION_DRIVER=array --env LOG_CHANNEL=stderr \
        "$@" \
        --entrypoint php "$image" artisan octane:frankenphp --host=0.0.0.0 --port=8080 >/dev/null
}

app_key="base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
secret="$(openssl rand -hex 32)"
mercure="$name-mercure"
plain="$name-plain"

echo "Smoke-testing $image${platform:+ ($platform)}"

step "1/14 Octane boots with the Mercure hub"
start_octane "$mercure" --env BROADCAST_CONNECTION=mercure --env "MERCURE_JWT_SECRET=$secret"
wait_for_healthy "$mercure" 120
base="http://$(address_of "$mercure")"
expect_status "$base/up" 200 '/up'
expect_status "$base/.well-known/mercure" 401 '/.well-known/mercure (the hub answers, anonymous subscriptions refused)'
docker exec "$mercure" test -f /app/storage/caddy/mercure.db \
    || fail "the hub's subscriptions database is not on the storage volume (/app/storage/caddy/mercure.db)"
echo "::endgroup::"
step "2/14 Startup logs carry no PHP warning"
logs="$(docker logs "$mercure" 2>&1 || true)"
echo "$logs"
if grep --extended-regexp "PHP (Warning|Notice|Deprecated)|Can't preload|Warning: " <<<"$logs"; then
    fail "PHP warnings at startup (see above)"
fi
echo "::endgroup::"
step "3/14 Octane boots without the hub (no BROADCAST_CONNECTION)"
start_octane "$plain"
wait_for_healthy "$plain" 120
plain_base="http://$(address_of "$plain")"
expect_status "$plain_base/up" 200 '/up'
expect_status "$plain_base/.well-known/mercure" 404 '/.well-known/mercure (no hub configured)'
echo "::endgroup::"
step "4/14 The Mercure preflight refuses an empty secret"
if output="$(run --rm --env BROADCAST_CONNECTION=mercure --env MERCURE_JWT_SECRET= "$image" 2>&1)"; then
    fail "the container started with BROADCAST_CONNECTION=mercure and an empty MERCURE_JWT_SECRET"
fi
expect_message "$output" 'MERCURE_JWT_SECRET'
expect_message "$output" 'openssl rand -hex 32'
echo "$output"
echo "::endgroup::"
step "5/14 The Mercure preflight refuses a malformed secret"
if output="$(run --rm --env BROADCAST_CONNECTION=mercure --env MERCURE_JWT_SECRET=too-short "$image" 2>&1)"; then
    fail "the container started with a MERCURE_JWT_SECRET too short to sign HS256 tokens"
fi
expect_message "$output" 'MERCURE_JWT_SECRET'
expect_message "$output" 'openssl rand -hex 32'
echo "$output"
echo "::endgroup::"
step "6/14 The image carries neither secrets nor development files"
run --rm --entrypoint sh "$image" -ec '
    cd /app
    for path in .env .env.production .env.local .DS_Store tests docs .github .mcp.json opencode.json \
        package-lock.json pnpm-lock.yaml pnpm-workspace.yaml tsconfig.json vite.config.js .editorconfig \
        Dockerfile .dockerignore bootstrap/cache/config.php storage/logs/laravel.log; do
        [ ! -e "$path" ] || { echo "unexpected in the image: /app/$path"; exit 1; }
    done
    for path in artisan composer.json VERSION LICENSE public/build/manifest.json vendor/autoload.php; do
        [ -s "$path" ] || { echo "missing from the image: /app/$path"; exit 1; }
    done
'
# The frankenphp base carries no GD: WebpConverter and AppIconFactory (the
# images:webp command) call it directly, and setasign/fpdf declares it too.
# A missing extension only shows up when someone runs that command — check
# it here instead, WebP included.
run --rm --entrypoint php "$image" -r \
    'exit(extension_loaded("gd") && function_exists("imagewebp") ? 0 : 1);' \
    || fail "the image cannot run GD with WebP support (images:webp would fail)"
versions="$(run --rm --entrypoint frankenphp "$image" version | head -n 1)"
echo "$versions"
# On the record of each release run: what the floating base tag resolved to.
[ -z "${GITHUB_STEP_SUMMARY:-}" ] || echo "\`$image\`: $versions" >> "$GITHUB_STEP_SUMMARY"
echo "::endgroup::"

# --- Shared stack helpers (both compose passes) ---------------------------

stack_up() {
    compose up --detach --wait --wait-timeout 240 2>&1 | tail -n 12
}

stack_diagnostics() {
    compose ps --all >&2 || true
    compose logs --no-log-prefix --tail 60 app worker postgres fake-embeddings >&2 || true
}

health_of() {
    docker inspect --format '{{.State.Health.Status}}' "$(compose ps --quiet "$1")"
}

# The hub's database lives on the storage bind mount: it has to outlive the
# containers, and the app has to boot again on the migrated database. Looked
# at from a container: Caddy creates its data directory as 0700 for root, out
# of reach of the user running this script on a Linux host.
hub_database_on_the_bind_mount() {
    run --rm --volume "$stack/storage:/storage:ro" --entrypoint sh "$image" -ec \
        'test -f /storage/caddy/mercure.db || { echo "on the storage mount:" >&2; ls -la /storage /storage/caddy >&2; exit 1; }'
}

step "7/14 The SQLite quick start comes up as a single healthy container"
# The quick start, verbatim: cp .env.example .env, then the two values it
# leaves to fill in. Everything lives in a throwaway directory so the stack
# never touches a developer's own .env and storage/. The storage mount starts
# out empty on purpose: the entrypoint has to build Laravel's skeleton itself
# (a fresh volume does not carry the git checkout's directories). The
# smoke-only extras appended below (fake embeddings endpoint, Mercure publish
# address) are stripped from the template first: dotenv keeps the first
# occurrence of a key.
stack="$(mktemp -d "${TMPDIR:-/tmp}/taskr-smoke.XXXXXX")"
export TASKR_SMOKE_IMAGE="$image"
mkdir -p "$stack/docker" "$stack/storage"
cp "$repo/docker-compose.yml" "$stack/"
cp "$repo/docker/postgres-init.sql" "$stack/docker/"
cp "$here/fake-embeddings.php" "$stack/"
{
    grep -v --regexp='^\(APP_KEY\|MERCURE_JWT_SECRET\|KNOWLEDGE_EMBEDDINGS_BASE_URL\|KNOWLEDGE_EMBEDDINGS_MODEL\|KNOWLEDGE_EMBEDDINGS_DIMENSIONS\|KNOWLEDGE_EMBEDDINGS_API_KEY\|MERCURE_URL\|MERCURE_PUBLIC_URL\|MERCURE_COOKIE_NAME\)=' "$repo/.env.example"
    printf '\nAPP_KEY=%s\nMERCURE_JWT_SECRET=%s\n' "$app_key" "$secret"
    cat <<'ENV'
KNOWLEDGE_EMBEDDINGS_BASE_URL=http://fake-embeddings:8000/v1
KNOWLEDGE_EMBEDDINGS_MODEL=fake
KNOWLEDGE_EMBEDDINGS_DIMENSIONS=8
MERCURE_URL=http://127.0.0.1:8080/.well-known/mercure
MERCURE_PUBLIC_URL=${APP_URL}/.well-known/mercure
MERCURE_COOKIE_NAME=mercure_access_token
ENV
} > "$stack/.env"

if ! stack_up; then
    stack_diagnostics
    fail "the SQLite quick start did not come up healthy (see above)"
fi

# One application container and the fake embeddings sidecar: no postgres, no
# dedicated worker — the supervisor inside app runs web, queue and scheduler.
services="$(compose ps --services | sort | tr '\n' ' ')"
[ "$services" = "app fake-embeddings " ] || { stack_diagnostics; fail "expected only app and the fake embeddings sidecar, got: $services"; }
[ "$(health_of app)" = healthy ] || { stack_diagnostics; fail "the app role is not healthy"; }
compose ps

stack_base="http://$(compose port app 8080 | head -n 1)"
expect_status "$stack_base/up" 200 '/up'
expect_status "$stack_base/.well-known/mercure" 401 '/.well-known/mercure'
echo "::endgroup::"

step "8/14 Migrations ran at boot, the supervisor runs every role, logs are clean"
if ! migrations="$(compose exec --no-TTY app php artisan migrate:status --no-interaction 2>&1)"; then
    stack_diagnostics
    fail "php artisan migrate:status failed: $migrations"
fi
echo "$migrations" | tail -n 6
if grep --quiet 'Pending' <<<"$migrations"; then
    fail "migrations were still pending after boot"
fi

# The image carries no ps/pgrep: read the process table from /proc.
roles="$(compose exec --no-TTY app sh -c 'for p in /proc/[0-9]*/cmdline; do tr "\0" " " < "$p" 2>/dev/null; echo; done' | grep --extended-regexp 'queue:work|schedule:work' || true)"
expect_message "$roles" 'queue:work'
expect_message "$roles" 'schedule:work'

# The queue role carries the hub's publish address, so a job can publish.
queue_env="$(compose exec --no-TTY app sh -c 'for p in /proc/[0-9]*/cmdline; do c=$(tr "\0" " " < "$p" 2>/dev/null); case "$c" in *queue:work*) tr "\0" "\n" < "${p%/cmdline}/environ" 2>/dev/null ;; esac; done' | grep '^MERCURE_URL=' || true)"
expect_message "$queue_env" 'MERCURE_URL=http'

if compose logs --no-log-prefix app | grep --extended-regexp 'ERROR|Exception'; then
    fail "errors in the app logs (see above)"
fi
logs="$(compose logs --no-log-prefix app 2>&1 || true)"
if grep --extended-regexp "PHP (Warning|Notice|Deprecated)|Can't preload|Warning: " <<<"$logs"; then
    fail "PHP warnings at startup (see above)"
fi
echo "::endgroup::"

step "9/14 The first account registers over HTTP and bootstraps its workspace"
jar="$stack/cookies.txt"
curl --silent --cookie-jar "$jar" --max-time 15 "$stack_base/register" --output "$stack/register.html"
token="$(grep -o 'name="csrf-token" content="[^"]*"' "$stack/register.html" | sed 's/.*content="\([^"]*\)".*/\1/')"
[ -n "$token" ] || fail "no csrf-token meta on /register"
code="$(curl --silent --cookie "$jar" --cookie-jar "$jar" --output /dev/null --write-out '%{http_code}' --max-time 20 \
    --request POST "$stack_base/register" \
    --header "X-CSRF-TOKEN: $token" --header "X-Requested-With: XMLHttpRequest" \
    --data-urlencode "name=Smoke Admin" \
    --data-urlencode "email=smoke@example.test" \
    --data-urlencode "password=smoke-password-123" \
    --data-urlencode "password_confirmation=smoke-password-123" \
    --data-urlencode "workspace_name=Smoke Workspace")"
[ "$code" = 302 ] || fail "registration returned HTTP $code instead of a 302 redirect"
counts="$(compose exec --no-TTY app php artisan tinker --execute='echo App\Models\User::count()."/".App\Models\Workspace::count()."/".((int) App\Models\User::first()->is_instance_admin);' 2>&1 | tail -n 1 | tr -d '[:space:]')"
[ "$counts" = "1/1/1" ] || fail "expected 1 user, 1 workspace, instance admin — got: $counts"
echo "::endgroup::"

step "10/14 The embedded worker vectorizes a page and the native engine ranks it"
if ! compose exec --no-TTY app php artisan tinker --execute '
$user = App\Models\User::firstOrFail();
$workspace = App\Models\Workspace::firstOrFail();
app(App\Support\WorkspaceContext::class)->set($workspace);
$project = App\Actions\Projects\CreateProject::run($workspace, $user, ["name" => "Smoke Project"]);
$issue = App\Actions\Issues\CreateIssue::run($workspace, ["project_id" => $project->id, "title" => "Smoke issue"], $user);
$page = App\Actions\Knowledge\CreateKnowledgePage::run($workspace, $user, ["title" => "Smoke page", "body" => "The quick brown fox jumps over the lazy dog."]);
echo "PAGE=".$page->id;
' > "$stack/writes.out" 2>&1; then
    cat "$stack/writes.out" >&2
    fail "the domain writes failed (see above)"
fi
page_id="$(sed -n 's/.*PAGE=\([^ ]*\).*/\1/p' "$stack/writes.out" | tr -d '[:space:]')"
[ -n "$page_id" ] || { cat "$stack/writes.out" >&2; fail "no page id in the writes output"; }

# CreateKnowledgePage dispatched VectorizeKnowledgePage: the supervisor's
# queue role must process it against the fake embeddings endpoint. The
# workspace global scope hides everything in a bare CLI process, so the
# context is set before reading.
deadline=$((SECONDS + 90))
until [ "$(compose exec --no-TTY app php artisan tinker --execute='app(App\Support\WorkspaceContext::class)->set(App\Models\Workspace::firstOrFail()); echo (int) (App\Models\KnowledgePage::first()->embedded_at !== null);' 2>/dev/null | tail -n 1 | tr -d '[:space:]')" = "1" ]; do
    if [ "$SECONDS" -ge "$deadline" ]; then
        stack_diagnostics
        fail "the embedded worker never vectorized the page"
    fi
    sleep 2
done

# The native engine answers inside the container, the app knows it, and a
# real vector scan ranks the page — the PHP fallback could do none of these.
version="$(compose exec --no-TTY app php -r 'echo (new Pdo\Sqlite("sqlite::memory:"))->query("SELECT vector_version()")->fetchColumn();' 2>&1 | tail -n 1 | tr -d '[:space:]')"
[ -n "$version" ] || fail "vector_version() did not answer in the container"
echo "sqlite-vector $version"
enabled="$(compose exec --no-TTY app php artisan tinker --execute='echo App\Support\SqliteVectorMode::enabled() ? "yes" : "no";' 2>&1 | tail -n 1 | tr -d '[:space:]')"
[ "$enabled" = "yes" ] || fail "SqliteVectorMode is not enabled in the single container"
ranked="$(compose exec --no-TTY app php artisan tinker --execute '
$workspace = App\Models\Workspace::firstOrFail();
app(App\Support\WorkspaceContext::class)->set($workspace);
$page = App\Models\KnowledgePage::firstOrFail();
$vector = App\Support\Embeddings::forWorkspaceId($workspace->id)->embed("quick brown fox");
$ranked = (new App\Support\SqliteVectorSearch())->rank($vector, [$page->id], 5);
echo count($ranked) ? $ranked[0]["id"] : "none";
' 2>&1 | tail -n 1 | tr -d '[:space:]')"
[ "$ranked" = "$page_id" ] || fail "the native scan did not rank the page first: $ranked (expected $page_id)"
echo "::endgroup::"

step "11/14 A subscriber receives a publication from the single container"
# A subscriber authorized the way the broadcaster authorizes one: its token
# factory, a subscribe grant on the topic of a private channel.
topic='https://laravel.alt/echo/channel/private-chat-threads.smoke'
mint="$(printf 'echo "TOKEN_START", app(Illuminate\Contracts\Broadcasting\Factory::class)->connection()->getHub()->getFactory()->create([new Symfony\Component\Mercure\Jwt\Grant([Symfony\Component\Mercure\Jwt\Grant::ACTION_SUBSCRIBE], ["%s"])]), "TOKEN_END";' "$topic")"
if ! raw_token="$(compose exec --no-TTY app php artisan tinker --execute "$mint" 2>&1)"; then
    fail "could not mint a subscriber token: $raw_token"
fi
token="$(sed -n 's/.*TOKEN_START\(.*\)TOKEN_END.*/\1/p' <<<"$raw_token" | tr -d '[:space:]')"
[ -n "$token" ] || fail "no subscriber token minted: $raw_token"

subscriber="$stack/subscriber.out"
encoded="${topic//:/%3A}"
encoded="${encoded//\\//%2F}"
: > "$subscriber"
(curl --no-buffer --silent --max-time 30 --header "Cookie: mercure_access_token=$token" \
    "$stack_base/.well-known/mercure?match=$encoded" > "$subscriber" 2>&1 &)

# The stream opens with a keep-alive comment: publishing before the
# subscription is established would miss the update (no replay without a
# Last-Event-ID).
deadline=$((SECONDS + 15))
until [ -s "$subscriber" ]; do
    if [ "$SECONDS" -ge "$deadline" ]; then
        cat "$subscriber" >&2
        fail "the subscriber could not connect to the hub"
    fi
    sleep 1
done

if ! compose exec --no-TTY app php artisan tinker --execute \
    'app(Illuminate\Contracts\Broadcasting\Factory::class)->connection()->broadcast([new Illuminate\Broadcasting\PrivateChannel("chat-threads.smoke")], "smoke.event", ["hello" => "from the single container"]);' > "$stack/publish.out" 2>&1; then
    cat "$stack/publish.out" >&2
    fail "the single container could not publish to the hub"
fi

deadline=$((SECONDS + 15))
until grep --quiet '\"event\":\"smoke.event\"' "$subscriber"; do
    if [ "$SECONDS" -ge "$deadline" ]; then
        echo "subscriber output:" >&2
        cat "$subscriber" >&2
        stack_diagnostics
        fail "the subscriber never received the update"
    fi
    sleep 1
done
grep --fixed-strings 'data: ' "$subscriber" | head -n 1
echo "::endgroup::"

step "12/14 The SQLite data survives a down/up"
hub_database_on_the_bind_mount || fail "the hub's database is not on the storage bind mount"
compose down >/dev/null 2>&1 || true
hub_database_on_the_bind_mount || fail "the hub's database did not survive docker compose down"
if ! stack_up; then
    stack_diagnostics
    fail "the single container did not come back up on an existing database (see above)"
fi
stack_base="http://$(compose port app 8080 | head -n 1)"
expect_status "$stack_base/up" 200 '/up (after a down/up)'
issues="$(compose exec --no-TTY app php artisan tinker --execute='app(App\Support\WorkspaceContext::class)->set(App\Models\Workspace::firstOrFail()); echo App\Models\Issue::count();' 2>&1 | tail -n 1 | tr -d '[:space:]')"
[ "$issues" = "1" ] || fail "the issue did not survive the down/up: $issues"
echo "::endgroup::"

step "13/14 The PostgreSQL stack comes up healthy: migrations at boot, app and worker"
# The PostgreSQL pass, explicit now that the template defaults to SQLite: the
# same quick-start file with the bundled PostgreSQL mode switched on — the
# exact active set the template shipped before the SQLite default.
compose down --volumes --remove-orphans >/dev/null 2>&1 || true
run --rm --volume "$stack:/stack" --entrypoint sh "$image" -c 'rm -rf /stack/storage/* /stack/storage/.[!.]*' >/dev/null 2>&1 || true
{
    grep -v --regexp='^\(APP_KEY\|MERCURE_JWT_SECRET\)=' "$repo/.env.example"
    printf '\nAPP_KEY=%s\nMERCURE_JWT_SECRET=%s\n' "$app_key" "$secret"
} > "$stack/.env"
sed -e 's/^DB_CONNECTION=sqlite$/DB_CONNECTION=pgsql/' \
    -e 's/^DB_DATABASE=storage\/database\.sqlite$/DB_DATABASE=taskr/' \
    -e 's/^# COMPOSE_PROFILES=bundled-db$/COMPOSE_PROFILES=bundled-db/' \
    -e 's/^# DB_USERNAME=postgres$/DB_USERNAME=postgres/' \
    -e 's/^# DB_PASSWORD=root$/DB_PASSWORD=root/' \
    "$stack/.env" > "$stack/.env.tmp" && mv "$stack/.env.tmp" "$stack/.env"

if ! stack_up; then
    stack_diagnostics
    fail "the compose stack did not come up healthy (see above)"
fi

for service in app worker; do
    [ "$(health_of "$service")" = healthy ] || { stack_diagnostics; fail "the $service role is not healthy"; }
done
compose ps

stack_base="http://$(compose port app 8080 | head -n 1)"
expect_status "$stack_base/up" 200 '/up'
expect_status "$stack_base/.well-known/mercure" 401 '/.well-known/mercure'

if ! migrations="$(compose exec --no-TTY app php artisan migrate:status --no-interaction 2>&1)"; then
    stack_diagnostics
    fail "php artisan migrate:status failed: $migrations"
fi
echo "$migrations" | tail -n 6
if grep --quiet 'Pending' <<<"$migrations"; then
    fail "migrations were still pending after boot"
fi

for service in app worker; do
    if compose logs --no-log-prefix "$service" | grep --extended-regexp 'ERROR|Exception'; then
        fail "errors in the $service logs (see above)"
    fi
done

hub_database_on_the_bind_mount || fail "the hub's database is not on the storage bind mount"
compose down >/dev/null 2>&1 || true
hub_database_on_the_bind_mount || fail "the hub's database did not survive docker compose down"
if ! stack_up; then
    stack_diagnostics
    fail "the compose stack did not come back up on an existing database (see above)"
fi
stack_base="http://$(compose port app 8080 | head -n 1)"
expect_status "$stack_base/up" 200 '/up (after a down/up)'
echo "::endgroup::"

step "14/14 The worker publishes to the hub, and a subscriber receives it"
# A queue worker is not a FrankenPHP request: it publishes over HTTP, which
# needs the hub's address from the container network (.env.example documents
# the pair). Plain HTTP here, hence a cookie name without the "__Secure-"
# prefix the protocol defaults to.
cat >> "$stack/.env" <<'ENV'
MERCURE_URL=http://app:8080/.well-known/mercure
MERCURE_PUBLIC_URL=${APP_URL}/.well-known/mercure
MERCURE_COOKIE_NAME=mercure_access_token
ENV
if ! stack_up; then
    stack_diagnostics
    fail "the compose stack did not come back up with MERCURE_URL set (see above)"
fi
stack_base="http://$(compose port app 8080 | head -n 1)"
expect_status "$stack_base/.well-known/mercure" 401 '/.well-known/mercure (the hub stays embedded with MERCURE_URL set)'

# A subscriber authorized the way the broadcaster authorizes one: its token
# factory, a subscribe grant on the topic of a private channel.
topic='https://laravel.alt/echo/channel/private-chat-threads.smoke'
mint="$(printf 'echo "TOKEN_START", app(Illuminate\Contracts\Broadcasting\Factory::class)->connection()->getHub()->getFactory()->create([new Symfony\Component\Mercure\Jwt\Grant([Symfony\Component\Mercure\Jwt\Grant::ACTION_SUBSCRIBE], ["%s"])]), "TOKEN_END";' "$topic")"
if ! raw_token="$(compose exec --no-TTY app php artisan tinker --execute "$mint" 2>&1)"; then
    fail "could not mint a subscriber token: $raw_token"
fi
token="$(sed -n 's/.*TOKEN_START\(.*\)TOKEN_END.*/\1/p' <<<"$raw_token" | tr -d '[:space:]')"
[ -n "$token" ] || fail "no subscriber token minted: $raw_token"

subscriber="$stack/subscriber.out"
encoded="${topic//:/%3A}"
encoded="${encoded//\\//%2F}"
: > "$subscriber"
(curl --no-buffer --silent --max-time 30 --header "Cookie: mercure_access_token=$token" \
    "$stack_base/.well-known/mercure?match=$encoded" > "$subscriber" 2>&1 &)

# The stream opens with a keep-alive comment: publishing before the
# subscription is established would miss the update (no replay without a
# Last-Event-ID).
deadline=$((SECONDS + 15))
until [ -s "$subscriber" ]; do
    if [ "$SECONDS" -ge "$deadline" ]; then
        cat "$subscriber" >&2
        fail "the subscriber could not connect to the hub"
    fi
    sleep 1
done

if ! compose exec --no-TTY worker php artisan tinker --execute \
    'app(Illuminate\Contracts\Broadcasting\Factory::class)->connection()->broadcast([new Illuminate\Broadcasting\PrivateChannel("chat-threads.smoke")], "smoke.event", ["hello" => "from the worker"]);' > "$stack/publish.out" 2>&1; then
    cat "$stack/publish.out" >&2
    fail "the worker could not publish to the hub"
fi

deadline=$((SECONDS + 15))
until grep --quiet '\"event\":\"smoke.event\"' "$subscriber"; do
    if [ "$SECONDS" -ge "$deadline" ]; then
        echo "subscriber output:" >&2
        cat "$subscriber" >&2
        stack_diagnostics
        fail "the subscriber never received the update the worker published"
    fi
    sleep 1
done
grep --fixed-strings 'data: ' "$subscriber" | head -n 1
echo "::endgroup::"

echo "Smoke test passed: $image"
