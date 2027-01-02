# Spec Delta

## Purpose

Lets a self-hoster install and configure a TaskR instance — choose a database mode, probe it, and generate a working environment — without assuming PostgreSQL is available.

## ADDED Requirements

### Requirement: SQLite is the default database mode
The install assistant SHALL offer an embedded SQLite mode (« no database server ») as the default choice, alongside the three existing PostgreSQL modes, and SHALL produce a valid SQLite configuration when run non-interactively with no `.env` present.

#### Scenario: Non-interactive run on an absent .env
- **WHEN** the assistant runs non-interactively and no `.env` exists
- **THEN** it writes a SQLite configuration and `migrate --force` followed by the application work without any PostgreSQL server

#### Scenario: Interactive choice
- **WHEN** the assistant runs interactively
- **THEN** the default selected mode is SQLite and the three PostgreSQL modes remain selectable

### Requirement: Existing configuration is detected and preserved
The assistant SHALL detect an existing `.env` already configured for a database mode and SHALL NOT rewrite its database settings.

#### Scenario: Existing PostgreSQL configuration
- **WHEN** an existing `.env` sets `DB_CONNECTION=pgsql`
- **THEN** the assistant leaves the PostgreSQL settings untouched

#### Scenario: Existing SQLite configuration
- **WHEN** an existing `.env` is already in SQLite mode
- **THEN** the assistant detects it and leaves the database settings untouched

### Requirement: Probing follows the selected mode
The assistant SHALL probe the database according to the selected mode and SHALL never run a PostgreSQL probe in SQLite mode.

#### Scenario: SQLite probe
- **WHEN** SQLite mode is selected
- **THEN** the probe verifies the `pdo_sqlite` driver, creates the database file when absent, and verifies it is writable

#### Scenario: No PostgreSQL probe in SQLite mode
- **WHEN** SQLite mode is selected
- **THEN** no PostgreSQL connection probe is executed

#### Scenario: Missing SQLite driver
- **WHEN** SQLite mode is selected and `pdo_sqlite` is unavailable
- **THEN** the assistant stops with an explicit message naming the missing driver

#### Scenario: PostgreSQL probe unchanged
- **WHEN** a PostgreSQL mode is selected
- **THEN** the existing PostgreSQL probe runs exactly as before

### Requirement: Generated environment matches the selected mode
The assistant SHALL write database settings matching the selected mode: in SQLite mode the connection and the database file path, with PostgreSQL-only variables commented out; in PostgreSQL modes today's settings, an explicit connection, and the mode's compose profile.

#### Scenario: SQLite environment written
- **WHEN** SQLite mode is selected
- **THEN** the generated `.env` sets `DB_CONNECTION=sqlite` and the database path, comments out `DB_HOST`, `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD`, and writes nothing else PostgreSQL-specific

#### Scenario: PostgreSQL environment unchanged
- **WHEN** a PostgreSQL mode is selected
- **THEN** the generated `.env` keeps today's settings, writes `DB_CONNECTION=pgsql` explicitly, and the existing tests stay green

#### Scenario: External mode starts its worker
- **WHEN** the external PostgreSQL mode is selected
- **THEN** the generated `.env` activates the `external-db` compose profile — the delivered Compose gates the queue worker behind it — and keeps unrelated profiles such as `diun`

### Requirement: Messages match the selected mode
The assistant's messages SHALL match the selected mode: no PostgreSQL or pgvector mention in SQLite mode, and an explicit PHP-fallback notice when the native vector binary is not configured.

#### Scenario: SQLite-mode messages
- **WHEN** SQLite mode is selected
- **THEN** the welcome and probe messages mention neither PostgreSQL nor pgvector

#### Scenario: Vector binary not configured
- **WHEN** the native vector binary is not configured
- **THEN** the assistant states explicitly that semantic search will use the PHP fallback

### Requirement: The shipped environment template leads with SQLite
`.env.example` SHALL present the SQLite mode first and as the default, with the PostgreSQL mounts as documented options, and SHALL describe the database file on the persistent volume, file-copy backup, and the vector binary embedded in the image.

#### Scenario: Unedited template targets SQLite
- **WHEN** a self-hoster copies `.env.example` to `.env` without editing it
- **THEN** the resulting configuration targets the SQLite mode by default

#### Scenario: PostgreSQL remains documented
- **WHEN** a self-hoster reads `.env.example`
- **THEN** the PostgreSQL mounts appear as commented, documented options

### Requirement: Source installation needs no PostgreSQL
Installing from sources SHALL yield a working SQLite instance with no PostgreSQL step and no mandatory Docker step.

#### Scenario: Composer setup without PostgreSQL
- **WHEN** a developer runs `composer setup` on a machine without PostgreSQL and without Docker
- **THEN** the migrations run on SQLite and the application responds
