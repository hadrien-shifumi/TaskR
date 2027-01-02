# Proposal

## Why

TaskR now ships as a single SQLite container by default (EPIC `01mb45r72t5mpqfwwm9jesm4c8`: T1–T4 delivered), but its entry doors still assume PostgreSQL. `php artisan taskr:install` — the `composer create-project` post-create hook every self-hoster runs first — only offers PostgreSQL modes, and `.env.example` ships `DB_CONNECTION=pgsql`. Meanwhile no CI gate runs `composer lint`, the SQLite suite, or the pgsql suite, so a regression on either database mode ships undetected. The zero-configuration database work is unreachable through the front door and unprotected behind it.

## What Changes

- `taskr:install` offers a « SQLite — embedded, no database server » mode as the **default** choice, alongside the three existing PostgreSQL modes, whose generated `.env` stays byte-identical. Default flip: new installations get SQLite where they got PostgreSQL before; an existing `.env` (already SQLite or `DB_CONNECTION=pgsql`) is detected and never rewritten.
- Probing follows the chosen mode: SQLite verifies `pdo_sqlite`, creates the database file when absent and checks writability; PostgreSQL keeps the current `DatabaseProber` untouched. A missing `pdo_sqlite`, or a vector binary not configured, is reported explicitly (logged PHP fallback).
- `.env.example` leads with the SQLite mode as default; the PostgreSQL mounts become documented options.
- The image smoke test gains a `lite` pass: the single container with no PostgreSQL — fresh boot, migrations at boot, healthcheck, first account registration, workspace and issue creation, semantic search **proven on the native vector path**, a job processed by the embedded worker, a live scheduler, and persistence across `down`/`up`.
- CI gates on PR: `composer lint`, `composer test` (SQLite), `composer test:pgsql` (PostgreSQL + pgvector service); both smoke passes run in `docker.yml` and `release.yml`.
- Coherence with the delivered Compose (scope addition approved during apply): PostgreSQL modes write `DB_CONNECTION=pgsql` explicitly, and the external mode activates the `external-db` profile so the dedicated queue worker starts — the pre-T4 installer commented the profiles out, which left external installs without a worker once T4 gated the worker behind profiles.

## Capabilities

### New Capabilities

- `installation`: how a TaskR instance is installed and configured — the `taskr:install` assistant's database-mode selection, the per-mode probing, and the `.env` it generates (`.env.example` being its template).

### Modified Capabilities

None — the spec inventory is empty; this change bootstraps the first capability. The smoke-test and CI-gate work changes no application behavior, so it is tracked in `tasks.md` only, not in a spec.

## Impact

- Code: `app/Console/Commands/InstallTaskr.php`, `app/Support/DatabaseProber.php` (or a SQLite sibling prober), `.env.example`, `tests/Feature/InstallTaskrCommandTest.php`.
- Verification: `.github/scripts/smoke-test-image.sh` (+ `smoke-test.compose.yml`), `.github/workflows/docker.yml`, `.github/workflows/release.yml`, new lint/test CI jobs.
- No new dependencies, no data-model change, no migration. PostgreSQL modes are a non-regression gate: same `.env` output, existing tests stay green.
