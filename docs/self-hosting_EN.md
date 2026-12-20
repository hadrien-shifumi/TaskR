# Self-hosting

TaskR is designed to be self-hosted: a multi-stage Docker image (`Dockerfile`,
FrankenPHP 1.13 / PHP 8.5, **Laravel Octane in worker mode**
`octane:frankenphp`, Vite build in a separate stage, `pdo_pgsql`, `intl`,
`bcmath` extensions…) runs in two roles: `web` (Octane, migrations at boot via
`docker/entrypoint.sh`) and `worker` (`queue:work`).

## 1. Docker Compose + prebuilt image (recommended)

Every version tag (`v*`) is built by CI as a multi-arch `linux/amd64` +
`linux/arm64` image and published on GHCR:
[`ghcr.io/hadrien-shifumi/taskr`](https://github.com/hadrien-shifumi/TaskR/pkgs/container/taskr).

```bash
git clone https://github.com/hadrien-shifumi/TaskR.git && cd TaskR
cp .env.example .env

# Edit .env:
#   APP_KEY=base64:…     # openssl rand -base64 32
#   MERCURE_JWT_SECRET=… # openssl rand -hex 32 (real-time hub, see below)
#   TASKR_VERSION=0.1.2  # pin a version instead of latest
#   TASKR_INSTANCE_MODE=private  # private (default) or public — see the update note below
#   When publicly exposed: APP_ENV=production, APP_DEBUG=false,
#   APP_URL=https://taskr.example.com, dedicated DB_PASSWORD (before first boot)

docker compose up -d
```

Note: generate `APP_KEY` with `openssl rand -base64 32` rather than
`docker compose run --rm app php artisan key:generate` — that command writes
the key inside the ephemeral container (`.env` is not mounted there), so it
would be lost. The container refuses to start, with a plain message, while
`MERCURE_JWT_SECRET` is empty or malformed — real-time is optional:
`BROADCAST_CONNECTION=null` starts without the hub.

Also configure outgoing mail (password resets, invitations, digests) before
a public deployment: `MAIL_MAILER=smtp` plus
`MAIL_HOST`/`MAIL_PORT`/`MAIL_USERNAME`/`MAIL_PASSWORD`/
`MAIL_FROM_ADDRESS`/`MAIL_FROM_NAME` in the `.env`. It defaults to
`MAIL_MAILER=log`, which writes mail to the logs instead of delivering it.
Running `php artisan taskr:install` (section 2 below) asks for it and tests
the send for you.

The app answers on http://localhost:8080 (`web` + `worker` roles + bundled
PostgreSQL 18/pgvector, active by default via `COMPOSE_PROFILES=bundled-db`).
Data persists in the `taskr-pgdata` volume and the `./storage` bind mount.
PostgreSQL is only exposed on `127.0.0.1:5433` (for artisan commands run from
the host); its credentials are read from `.env`
(`DB_USERNAME`/`DB_PASSWORD`/`DB_DATABASE`, only used at the volume's first
boot). By default compose tracks `latest` — pin an exact version with
`TASKR_VERSION=0.1.2` in the `.env`.

The first visit opens the sign-up page: the **first account created becomes
the instance administrator**, then sign-up closes — later accounts arrive
**by invitation**, from a workspace (see the update note below for an
existing installation).

Updating:

```bash
docker compose exec postgres pg_dump -U postgres taskr > backup-$(date +%F).sql  # backup recommended
git pull                   # docker-compose.yml / .env.example do not live in the GHCR image
docker compose pull
docker compose up -d   # migrations run at the web role's startup
```

> If you pinned `TASKR_VERSION` (recommended in production), that is the real
> update gesture: bump it to the new version in the `.env` before the
> `pull`, otherwise `docker compose pull` re-downloads the old one.

> To be notified of new versions, enable the `diun` profile
> (`COMPOSE_PROFILES=bundled-db,diun` in the `.env`, then
> `docker compose up -d`): [Diun](https://crazymax.dev/diun/) checks GHCR
> every 6 hours and reports every new stable tag — in the logs
> (`docker compose logs diun`) or through any `DIUN_NOTIF_*` channel set in
> the `.env` (Telegram, ntfy, mail…). It never deploys anything: updating
> remains the explicit gesture above, migrations included.

> When publicly exposed: `APP_ENV=production`, `APP_DEBUG=false`, a correct
> `APP_URL`, a dedicated `DB_PASSWORD` before the first boot, and a reverse
> proxy doing TLS termination in front of port 8080 (the image serves HTTP).

> The **Chatbot section (in-app AI assistant) is served by default**. An
> installation whose `.env` still says `TASKR_FEATURE_CHAT=false` (the
> default until 0.4.2) keeps it hidden: no navigation entry, the `/chatbot`
> pages answer 404. Remove the line or set `TASKR_FEATURE_CHAT=true` to
> expose it; the AI settings screen stays usable in both cases. The
> assistant itself needs a chat provider, which each workspace owner
> configures in *Settings → AI* (see the
> [user guide](user-guide_EN.md#ai-assistant-chatbot)).

> ⚠️ **Updating to 0.6.0: an existing installation switches to private.**
> It moves to `private` mode: public sign-up closes and the oldest account
> is promoted to **instance administrator**. To keep the previous openness,
> add `TASKR_INSTANCE_MODE=public` to the `.env`; run `php artisan
> config:clear` if the config is cached, then restart. Administrators are
> managed from the terminal: `php artisan taskr:admin <email|id>` to grant,
> `--revoke` to remove — the last administrator can never be revoked.

### Mercure hub (real-time)

The docker deployment embeds a **Mercure hub**: Octane's FrankenPHP server
derives its configuration from the broadcasting connection
(`config/broadcasting.php`, created app-level to freeze the contract) when
`BROADCAST_CONNECTION=mercure` — the hub then answers on
`/.well-known/mercure`, the application's own domain (no extra port opens,
everything stays inside the web container).

- **Environment variables**: `MERCURE_JWT_SECRET` (generated with
  `openssl rand -hex 32` — bare hex, 64 characters, set in the `.env`
  before the first boot; the container refuses to start while it is empty or
  malformed). The `worker` container is not a web request: to publish to the
  hub it needs its address. Docker Compose hands the worker the three
  defaults that target the embedded hub (`docker-compose.yml`, since
  `0.4.2`): `MERCURE_URL=http://app:8080/.well-known/mercure`,
  `MERCURE_PUBLIC_URL=${APP_URL}/.well-known/mercure` and
  `MERCURE_COOKIE_NAME=mercure_access_token` — nothing to add to the `.env`,
  and a value set there wins. Outside Compose, set them yourself: a
  plain-HTTP deployment needs the cookie name without the `__Secure-`
  prefix, a hub living on another domain gets both URL variables pointing
  at it instead. Optional otherwise: `MERCURE_ASYNC` (async publishing,
  default: synchronous).
- **Persistence**: the hub's subscriptions database is a BoltDB file —
  it lives in Caddy's data directory, which the image pins to the
  already-mounted storage volume (`Dockerfile`, `XDG_DATA_HOME` →
  `/app/storage/caddy/mercure.db`), so it survives container image updates.
- **Known traps**: the hub is excluded from Caddy compression (Octane's
  Caddyfile stub), subscription logging stays silent, and the
  `authorization` parameter of subscription requests is reDACTed.
- **Manual verification** (the live hub is not provable in Pest — FrankenPHP
  does not run under `artisan serve`):

```bash
docker compose up -d
curl -i $APP_URL/.well-known/mercure
# HTTP/1.1 401 Unauthorized  (anonymous subscriptions refused: the hub answers)
```

An authorized subscription needs a token minted by the application, so that
second half is left to CI: every pull request and release runs an update
published by the worker through the hub to a subscriber
(`.github/scripts/smoke-test-image.sh`).

### External (managed) database

To point at an external or managed PostgreSQL (Supabase, Neon, Scaleway…)
instead of the bundled database:

1. In the `.env`, comment out `COMPOSE_PROFILES=bundled-db` — the `postgres`
   service disappears from the stack.
2. Fill in the connection: either the distinct variables
   (`DB_HOST`/`DB_PORT`/`DB_USERNAME`/`DB_PASSWORD`), or a single line
   `DB_URL=postgres://user:password@host:5432/taskr?sslmode=require`
   (`DB_SSLMODE=require` works too, `prefer` by default).
3. Prerequisite: PostgreSQL **with the pgvector extension**. Run
   `CREATE EXTENSION IF NOT EXISTS vector;` on the target database before the
   first start — the migration creating the `embedding vector(N)` column
   (dimension read from `KNOWLEDGE_EMBEDDINGS_DIMENSIONS`, 1024 by default,
   at migration time) runs automatically at the web role's boot and fails
   without the extension. That dimension is the instance-wide storage size:
   every embeddings provider — the global one or any workspace's own — must
   produce vectors of exactly this size.
4. `docker compose up -d`: the app starts without waiting for the bundled
   database, migrations run as usual. Backups are then managed provider-side
   (the compose `pg_dump` only applies to the bundled database).

### Scheduled tasks (trash, PDF exports, digests)

Three tasks run on a schedule: a daily purge of the knowledge base's trash
at 3:00 AM, a daily purge of PDF exports at 3:30 AM
(`knowledge:prune-exports`) and hourly sending of the e-mail digests.
**They only run while Laravel's scheduler runs continuously** — without
it, the trash fills up without emptying and PDF exports pile up:

```bash
php artisan schedule:work   # dedicated process (container, supervisor…), or in crontab:
* * * * * cd /path/to/taskr && php artisan schedule:run >> /dev/null 2>&1
```

The provided `docker-compose.yml` only starts the `web` and `worker` roles
— no service runs the scheduler. Add one, modeled on the `worker`:

```yaml
  scheduler:
    image: ghcr.io/hadrien-shifumi/taskr:${TASKR_VERSION:-latest}
    pull_policy: always
    container_name: taskr-scheduler
    command: ["php", "artisan", "schedule:work"]
    env_file: .env
    environment:
      DB_HOST: ${DB_HOST:-postgres}
      DB_PORT: ${DB_PORT:-5432}
      APP_URL: ${APP_URL:-http://localhost:8080}
    volumes:
      - ./storage:/app/storage
    depends_on:
      app:
        condition: service_healthy
    restart: unless-stopped
```

PDF exports purge (`knowledge:prune-exports`): a successful export stays
downloadable for `KNOWLEDGE_EXPORT_RETENTION_DAYS` days and a failure's
trace is kept for `KNOWLEDGE_EXPORT_FAILED_RETENTION_HOURS` hours, both
counted from the moment the export was requested. An export without
progress for 24 hours is also marked "failed" (fixed threshold, not
configurable). Final PDFs live in `storage/app/private` — the `./storage`
mount, already persistent: include it in your backups; the rendering's
temporary chunks go through `storage/app/tmp`, safe to wipe. The command
accepts `--dry-run` to list what would be purged without deleting
anything:

```bash
php artisan knowledge:prune-exports --dry-run
```

Retention durations, to adjust in the `.env`:

```bash
# PDF export retention durations (daily purge at 3:30 AM):
#   KNOWLEDGE_EXPORT_RETENTION_DAYS=7           # a "ready" PDF stays downloadable for 7 days
#   KNOWLEDGE_EXPORT_FAILED_RETENTION_HOURS=48  # a failure's trace is kept for 48 hours
# (both counted from the moment the export was requested)
```

## 2. `composer create-project` (self-hosted, no Docker)

Same installer as [`installation_EN.md`](installation_EN.md) above —
`composer create-project hadrien-shifumi/taskr && cd taskr && php artisan
taskr:install` — configured for a public/production deployment when the
wizard asks (`APP_ENV=production`, `APP_DEBUG=false`, the real `APP_URL`),
with outgoing mail configured (SMTP, with a test send) along the way. Serve
it behind Octane (`php artisan octane:start`) or any PHP-FPM setup, with a
reverse proxy doing TLS termination.

Updating: this install has no `.git` history to `git pull` from — run `php
artisan taskr:update` (see [`installation_EN.md`](installation_EN.md)). It checks
GitHub for a newer release and applies it in place, then offers to run
`composer install`, rebuild the frontend and migrate.

## 3. From the sources

PHP ≥ 8.3, Node 22, PostgreSQL + pgvector: follow
[`installation_EN.md`](installation_EN.md) — `composer setup`, then serve with
`composer dev` or the local image (`docker compose up --build`).
