# Installation (local development)

Prerequisites: PHP ≥ 8.3 (8.5 recommended), Node 22+, Composer, Docker (for PostgreSQL).

## Option a — `composer create-project` (latest published release)

```bash
composer create-project hadrien-shifumi/taskr
cd taskr
php artisan taskr:install
```

The wizard (started automatically by `create-project`) asks where the
database runs (bundled docker / local dev on 5433 / external managed
PostgreSQL), the knowledge base embeddings provider (OpenAI, Ollama, Mistral
presets or any OpenAI-compatible custom endpoint), and how outgoing mail
should be sent — password resets, invitations, digests (an SMTP server, or
staying on the log-only mode until one is configured), tests the database
connection, the embeddings endpoint and a test e-mail send if you want,
writes the `.env` (without touching the keys it does not manage), generates
the `APP_KEY`, then offers migrations and the frontend build. It sets
`KNOWLEDGE_EMBEDDINGS_DIMENSIONS` **before** the first migration, as the
pgvector column requires. Re-runnable at any time
(`php artisan taskr:install`), it is idempotent; without an interactive
terminal it falls back to the values detected in the `.env`.

**Updating a `create-project` install**: this install has no `.git` history
to `git pull` from (`create-project` downloads a release archive, not a
clone). Run `php artisan taskr:update` instead — it checks GitHub for a newer
release, downloads and applies it in place (every tracked file is
overwritten or added; `.env`, `storage/` data, `vendor/` and `node_modules/`
are never part of the archive, so they are left untouched), then offers to
run `composer install`, rebuild the frontend and run the migrations. Add
`--check` to only report whether an update is available, or `--force` to
skip every confirmation (required in non-interactive contexts, e.g. a cron
job). Back up your database before running it — see
[`self-hosting_EN.md`](self-hosting_EN.md) for the equivalent `git pull`-based
procedure if you cloned the sources instead.

## Option b — from a clone of the sources

```bash
cp .env.example .env         # then uncomment DB_HOST=127.0.0.1 and DB_PORT=5433 ("host dev" mode, see .env.example)
docker compose up -d postgres  # PostgreSQL 18 + pgvector exposed on port 5433 (see docker-compose.yml)
composer setup               # install dependencies, app key, migrations, npm install, Vite build
composer dev                 # starts the server, queue, logs and Vite (php artisan dev)
```

The app is then served on http://localhost:8000. Remember to set `APP_NAME=Taskr` in your `.env`. The installation is **private by default** (`TASKR_INSTANCE_MODE=private`): the first account created from the sign-up page becomes the **instance administrator**; later accounts arrive by invitation (see [`self-hosting_EN.md`](self-hosting_EN.md)).

Notable configuration (`.env`):

- `DB_*`: PostgreSQL (port **5433** by default with the compose file, so local artisan commands hit the same database as the containers). The **pgvector** extension is required for the knowledge base semantic search.
- `KNOWLEDGE_EMBEDDINGS_*` (optional): any OpenAI-compatible embeddings
  endpoint (OpenAI, Ollama, vLLM, LM Studio, Mistral…) for vectorizing
  knowledge pages. Four variables: `KNOWLEDGE_EMBEDDINGS_BASE_URL`,
  `KNOWLEDGE_EMBEDDINGS_API_KEY`, `KNOWLEDGE_EMBEDDINGS_MODEL` and
  `KNOWLEDGE_EMBEDDINGS_DIMENSIONS` (dimension returned by the model, 1024 by
  default) — see “[Bring your own embeddings provider](#bring-your-own-embeddings-provider)” below.
  These variables are the **instance-wide default**: each workspace owner can
  override the provider from the workspace settings (→ *Semantic search*),
  keeping the instance's dimension.
- `KNOWLEDGE_VECTOR_DRIVER` (optional): `auto` uses pgvector on PostgreSQL
  and, on SQLite, sqlite-vec only when the extension, table, columns and
  dimension are compatible. sqlite-vec requires **PHP ≥ 8.4** with
  `Pdo\Sqlite::loadExtension()`. Otherwise, `auto` logs the cause and uses
  the PHP driver over the JSON embeddings; on PHP 8.3, explicitly choose
  `KNOWLEDGE_VECTOR_DRIVER=php`.
- `MAIL_*` (optional but recommended before a public deployment): the
  sending transport (`MAIL_MAILER=smtp` plus `MAIL_HOST`/`MAIL_PORT`/
  `MAIL_USERNAME`/`MAIL_PASSWORD`) and the sender identity
  (`MAIL_FROM_ADDRESS`/`MAIL_FROM_NAME`). Defaults to `MAIL_MAILER=log`:
  mail (password resets, invitations, digests) is written to the logs
  instead of actually delivered. Handled by the `taskr:install` wizard
  (option a, with a test send), edit it by hand otherwise.
- `TASKR_INSTANCE_MODE` (optional): the instance mode — `private`
  (default) or `public`. Private: public sign-up only serves the very first
  account, which becomes the instance administrator, then closes; later
  accounts arrive by invitation and workspace creation is reserved to
  instance administrators. Public: anyone signs up (with a workspace). An
  unknown or empty value closes the instance. Edit it by hand in the `.env`,
  then `php artisan config:clear` if the config is cached.

A local “prod-like” deployment is also possible (switch back to mode 1:
re-comment `DB_HOST`/`DB_PORT` in the `.env`): `docker compose up -d` starts
the published image (Octane/FrankenPHP app on http://localhost:8080, queue
worker, PostgreSQL/pgvector); `docker compose up -d --build` builds the image
locally to test your own changes.

## Bring your own embeddings provider

The knowledge base semantic search works with any OpenAI-compatible
embeddings endpoint. Fill four variables in the `.env`:

```bash
KNOWLEDGE_EMBEDDINGS_BASE_URL=    # e.g. https://api.openai.com/v1
KNOWLEDGE_EMBEDDINGS_API_KEY=
KNOWLEDGE_EMBEDDINGS_MODEL=       # e.g. text-embedding-3-small
KNOWLEDGE_EMBEDDINGS_DIMENSIONS=  # dimension returned by the model (1024 by default)
```

Provider examples:

| Provider           | Endpoint                  | Model                  | Dimensions       |
| ------------------ | ------------------------- | ---------------------- | ---------------- |
| OpenAI             | `https://api.openai.com/v1` | `text-embedding-3-small` | 1536           |
| Ollama             | `http://localhost:11434/v1` | `nomic-embed-text`     | 768              |
| vLLM / LM Studio   | `http://localhost:8000/v1`  | your local model       | depends on model |
| Mistral            | `https://api.mistral.ai/v1` | `mistral-embed`        | 1024             |

> ⚠️ Set `KNOWLEDGE_EMBEDDINGS_DIMENSIONS` **before** `php artisan migrate`:
> the pgvector `vector(N)` column and its index are sized from this value at
> migration time. If the config is cached, run `php artisan config:clear`
> before changing the value.

A built-in guard compares the dimension returned by the provider with the
configured one: on mismatch, vectorization and search fail with an explicit
message (adjust `KNOWLEDGE_EMBEDDINGS_DIMENSIONS`) rather than an obscure
pgvector error. Without configuration, semantic search disables itself
cleanly — writing and browsing remain fully usable.

**Per-workspace providers.** The `.env` variables above configure the
instance-wide default. Each workspace owner can set the workspace's own
provider (endpoint, model, API key — encrypted at rest) from the workspace
settings, → *Settings → Semantic search*: web searches, AI agents and page
vectorization then use it for that workspace only. The save-time probe only
accepts a provider producing vectors of the instance's dimension
(`KNOWLEDGE_EMBEDDINGS_DIMENSIONS`); the advanced "requested dimension" option
covers models that downscale their vectors (e.g. OpenAI's
`text-embedding-3-small` asked for 1024). After switching a workspace's
provider, re-vectorize it from the settings page or with
`php artisan knowledge:reembed --workspace={workspace_ulid}`.

**Changing the model or dimension on an existing instance**
(PostgreSQL + pgvector):

1. `php artisan config:clear`, then update the `.env` (new
   `KNOWLEDGE_EMBEDDINGS_MODEL` and `KNOWLEDGE_EMBEDDINGS_DIMENSIONS`).
2. On the database, replace `N` with the new dimension and run:

   ```sql
   DROP INDEX knowledge_pages_embedding_ivfflat;
   UPDATE knowledge_pages SET embedding = NULL, embedded_at = NULL;
   ALTER TABLE knowledge_pages ALTER COLUMN embedding TYPE vector(N);
   CREATE INDEX knowledge_pages_embedding_ivfflat
       ON knowledge_pages USING ivfflat (embedding vector_cosine_ops);
   ```

3. Re-vectorize every page: `php artisan knowledge:reembed`.

**SQLite + sqlite-vec**: the JSON column stays the source of truth and the
vec0 table is a rebuildable secondary index, so no SQL resize is needed:

1. `php artisan config:clear`, then update the `.env` (new
   `KNOWLEDGE_EMBEDDINGS_MODEL` and `KNOWLEDGE_EMBEDDINGS_DIMENSIONS`).
2. Swap the index and purge the embeddings computed at the old dimension:
   `php artisan knowledge:rebuild-vector-index --alter-dimensions`
   (without the flag, a dimension mismatch is refused loudly, never applied
   silently).
3. Re-vectorize every page: `php artisan knowledge:reembed`.

**Rebuild vs re-embed.** `knowledge:rebuild-vector-index` copies the stored
JSON embeddings into the vec0 index — no provider call, no HTTP. It creates
a missing table, purges orphaned entries, and accepts a `--workspace` option
to limit the work to one workspace. Use it after restoring a SQLite base or
when the index was lost. `knowledge:reembed` recomputes every vector through
the embeddings provider (queued jobs): use it after changing the model, the
provider or the dimensions.
