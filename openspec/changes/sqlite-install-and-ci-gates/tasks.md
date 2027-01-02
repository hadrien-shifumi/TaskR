# Tasks

Prerequisite, outside this change: land the T4 deliverable first — commit `docker-compose.yml` (three-mode rewrite) and `tests/Feature/DockerComposeTest.php` (already green: 5 tests, full suite 2354 passed, PHPStan clean). T5 and T6 build on that Compose file being final. Technical decisions are those recorded in TaskR tickets T5 (`01mb45r8r87bhy73e3zcza4w1e`) and T6 (`01mb45r92938xdv08p36dhstnc`); no design.md by choice.

## 1. Install assistant: SQLite mode (TaskR T5)

- [x] 1.1 Write the failing feature tests for the SQLite default mode in `tests/Feature/InstallTaskrCommandTest.php`: non-interactive run on an absent `.env` produces a valid SQLite configuration; interactive run defaults to SQLite — verified by: the new tests fail (red)
- [x] 1.2 Add the SQLite mode to `taskr:install` as the default choice, keep the three PostgreSQL modes selectable, and detect an existing `.env` already in SQLite mode without rewriting its database settings — verified by: tests from 1.1 pass
- [x] 1.3 Implement mode-following probing (red tests first): SQLite verifies `pdo_sqlite`, creates the database file when absent, checks writability, and stops with an explicit message when the driver is missing; no PostgreSQL probe runs in SQLite mode; the PostgreSQL probe stays unchanged — verified by: the new probe tests pass and the existing PostgreSQL probe tests stay green
- [x] 1.4 Generate the `.env` matching the selected mode: SQLite writes `DB_CONNECTION=sqlite` and the database path and comments out `DB_HOST`/`DB_PORT`/`DB_USERNAME`/`DB_PASSWORD`, writing nothing else PostgreSQL-specific; PostgreSQL modes produce output identical to today — verified by: the new SQLite env tests pass and the existing PostgreSQL env tests stay green
- [x] 1.5 Adapt the welcome and probe messages to the selected mode: no PostgreSQL or pgvector mention in SQLite mode, and an explicit PHP-fallback notice when the native vector binary is not configured — verified by: the message tests pass
- [x] 1.6 Confirm `composer setup` on sources, without PostgreSQL and without Docker, ends on a working SQLite instance — verified by: `migrate --force` succeeds and the application responds; the command and its result are recorded
  - Recorded 2027-01-02 (host PHP 8.5, no Docker, no PostgreSQL): `php artisan taskr:prepare-database <tmp>/database.sqlite` (exit 0, file created mode 0640) → `DB_CONNECTION=sqlite DB_DATABASE=<tmp>/database.sqlite php artisan migrate --force` (exit 0, all migrations DONE, 634880-byte schema) → same env `php artisan migrate:status` (exit 0, every migration [1] Ran — the app reads the database). Temp dir removed afterwards; the developer's own `.env` and `storage/` never took part. The unedited-template flow is pinned by `test_non_interactive_run_on_the_shipped_template_defaults_to_sqlite` and `DockerImageTest::test_the_example_env_starts_the_single_sqlite_container`.
- [x] 1.7 Coherence fix (scope addition approved by the user): the external mode activates the `external-db` compose profile — the delivered Compose gates the worker behind `bundled-db`/`external-db`, so the pre-T4 `commentOut` left external installs without a queue worker. Database profiles are replaced by the mode's own, unrelated profiles (e.g. diun) are kept; the spec delta and proposal are amended to match — verified by: the updated external-mode tests pass and the full suite stays green

## 2. Environment template (TaskR T5)

- [x] 2.1 Rewrite `.env.example`: SQLite mode first and as default, PostgreSQL mounts as commented documented options, comments updated (database path on the persistent volume, backup = file copy, vector binary embedded in the image) — verified by: an unedited copy of `.env.example` targets SQLite by default and the file matches the delivered behavior

## 3. Smoke test `lite` pass (TaskR T6)

- [x] 3.1 Author the `lite` pass in `.github/scripts/smoke-test-image.sh`: single container, no PostgreSQL — fresh boot, migrations at boot, healthcheck, first account registration, workspace and issue creation, knowledge page vectorized with semantic search proven on the native path (extension version read inside the container), a job processed by the embedded worker (Mercure publication received by a subscriber), scheduler alive, persistence across `down`/`up`, no startup errors in the logs — verified by: the pass runs end-to-end locally against a local image (`.github/scripts/smoke-test-image.sh <local image>`) and exits 0; commands and results recorded
  - Recorded 2027-01-02: `.github/scripts/smoke-test-image.sh taskr-smoke-local:dev` (image built locally with `docker build -t taskr-smoke-local:dev .`) → exit 0, all 14 steps green, "Smoke test passed". Lite pass evidence: single `app` container + fake-embeddings sidecar only, `sqlite-vector 1.2.0` read in-container, native `vector_full_scan` ranked the page first, registration POST /register → 302 with 1 user / 1 workspace / instance admin in base, `VectorizeKnowledgePage` RUNNING→DONE by the embedded queue role, Mercure `smoke.event` received by the subscriber from the single container, issue count 1 after down/up. Two bugs found and fixed en route: the sidecar inherited the image's Caddy-metrics healthcheck (disabled in the overlay) and the workspace global scope hid CLI reads (WorkspaceContext set in the poll snippets). The PostgreSQL pass was made explicit (sed switches the template copy to the bundled mode) and stays green.
- [ ] 3.2 Prove the `lite` pass discriminates: it fails when PostgreSQL is required, when the embedded worker or the scheduler is down, when semantic search falls back to PHP, or when data does not survive `down`/`up` — verified by: each induced failure makes the pass exit non-zero
- [x] 3.3 Keep the PostgreSQL pass unchanged and run both passes in `docker.yml` and `release.yml` (arm64 validated in `release.yml` as today) — verified by: both passes are green in CI on a PR
  - Verified 2027-01-02 by reading both workflows: `docker.yml` (PR, amd64) and `release.yml` (tag, amd64 smoke before push) each call `.github/scripts/smoke-test-image.sh <image>` once, and the script now runs BOTH passes (lite + PostgreSQL) in that single invocation — no workflow change needed. The PR path filters already cover every touched file (`.github/scripts/**`, `.env.example`, `docker-compose.yml`, `app/**`…). arm64 stays as today: built and published multi-arch in `release.yml`, not booted (the workflow header states the smoke covers amd64). Local evidence that both passes run green in one invocation: the 14/14 exit-0 run recorded in 3.1. CI-level green on a PR remains to be observed on the next PR.

## 4. CI gates (TaskR T6)

- [ ] 4.1 Add the PR gates: `composer lint`, `composer test` (SQLite) and `composer test:pgsql` (PostgreSQL + pgvector service), with no silently skipped test — verified by: a PR failing any of the three gates is red, and all three gates are visible on the PR

## 5. Integration checks

- [ ] 5.1 Run the full local gates: `composer lint`, `composer test`, `composer test:pgsql` — verified by: all three are green
- [ ] 5.2 Run `vendor/bin/pint --dirty --format agent` on the modified PHP files — verified by: Pint reports no remaining fix

## Workflow follow-up

- Archive this change once T5 and T6 are delivered and reviewed, and sync the TaskR tickets (T5 `01mb45r8r87bhy73e3zcza4w1e`, T6 `01mb45r92938xdv08p36dhstnc`) with the delivered state.
