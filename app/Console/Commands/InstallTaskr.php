<?php

namespace App\Console\Commands;

use App\Enums\EmbeddingPreset;
use App\Support\BootPlan;
use App\Support\DatabaseProber;
use App\Support\EmbeddingDimensionMismatch;
use App\Support\Embeddings;
use App\Support\EnvFile;
use App\Support\MailProber;
use App\Support\SqliteProber;
use App\Support\SqliteVectorMode;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\RequestException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

#[Signature('taskr:install')]
#[Description('Interactive installer: configure the database mode, the embeddings provider, outgoing mail and the app key in .env, then optionally migrate and build the frontend.')]
class InstallTaskr extends Command
{
    /** @var array<string, string> */
    private const DATABASE_MODES = [
        'sqlite' => 'SQLite — embedded file, no database server',
        'bundled' => 'Docker — bundled PostgreSQL (compose profile bundled-db)',
        'local' => 'Local development — app on the host, bundled PostgreSQL (127.0.0.1:5433)',
        'external' => 'External / managed PostgreSQL',
    ];

    /** @var array<string, string> */
    private const MAIL_MODES = [
        'smtp' => 'SMTP server',
        'log' => 'Not yet — write e-mails to the log only',
    ];

    public function __construct(
        private readonly DatabaseProber $prober,
        private readonly MailProber $mailProber,
        private readonly SqliteProber $sqliteProber,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $path = $this->laravel->environmentFilePath();

        if (! is_file($path)) {
            $example = base_path('.env.example');

            if (! is_file($example)) {
                $this->components->error('No .env file and no .env.example to start from.');

                return self::FAILURE;
            }

            copy($example, $path);
        }

        $env = EnvFile::load($path);
        $interactive = $this->input->isInteractive();

        $this->components->info('Welcome to TaskR! This wizard writes the database, embeddings and application settings to your .env file.');

        // --- Database -----------------------------------------------------
        $detected = $this->detectDatabaseMode($env);
        $mode = $interactive
            ? $this->choice('Where will the database run?', self::DATABASE_MODES, $detected)
            : $detected;

        /** @var array{host: string, port: string, database: string, username: string, password: string} $database */
        $database = match ($mode) {
            'sqlite' => [
                'host' => '',
                'port' => '',
                'database' => $this->sqliteDatabasePath($env),
                'username' => '',
                'password' => '',
            ],
            'external' => [
                'host' => (string) ($this->ask('Database host', $env->peek('DB_HOST') ?? '127.0.0.1')),
                'port' => (string) ($this->ask('Database port', $env->peek('DB_PORT') ?? '5432')),
                'database' => (string) $this->ask('Database name', $env->peek('DB_DATABASE') ?? 'taskr'),
                'username' => (string) $this->ask('Database user', $env->peek('DB_USERNAME') ?? 'postgres'),
                'password' => (string) ($this->secret('Database password (leave empty to keep the current one)') ?? ''),
            ],
            'local' => [
                'host' => '127.0.0.1',
                'port' => '5433',
                'database' => (string) $this->ask('Database name', $env->peek('DB_DATABASE') ?? 'taskr'),
                'username' => (string) $this->ask('Database user', $env->peek('DB_USERNAME') ?? 'postgres'),
                'password' => (string) ($this->secret('Database password (leave empty to keep the current one)') ?? ''),
            ],
            default => [
                'host' => '',
                'port' => '',
                'database' => (string) ($env->peek('DB_DATABASE') ?? 'taskr'),
                'username' => (string) ($env->peek('DB_USERNAME') ?? 'postgres'),
                'password' => (string) ($env->peek('DB_PASSWORD') ?? 'root'),
            ],
        };

        if ($mode === 'local' || $mode === 'external') {
            $database['password'] = $database['password'] !== ''
                ? $database['password']
                : (string) ($env->peek('DB_PASSWORD') ?? 'root');
        }

        /** @var array{driver: bool, ok: bool, message: string}|null $sqliteProbe */
        $sqliteProbe = null;

        if ($mode === 'sqlite') {
            // Local and instant, unlike the network probes below: it runs
            // in every SQLite mode, interactive or not.
            $sqliteProbe = $this->sqliteProber->probe($this->absoluteDatabasePath($database['database']));

            if (! $sqliteProbe['driver']) {
                $this->components->error($sqliteProbe['message']);

                return self::FAILURE;
            }

            if (! $sqliteProbe['ok']) {
                $this->components->warn($sqliteProbe['message']);
            } else {
                $this->components->info($sqliteProbe['message']);
            }

            // The native engine comes with the Docker image (preloaded
            // module) or from a configured binary; without either the
            // search degrades to PHP — say so before the recap.
            $vectorBinary = $env->peek('SQLITE_VECTOR_BINARY');

            if (! SqliteVectorMode::preloaded() && ($vectorBinary === null || $vectorBinary === '')) {
                $this->components->warn('No native vector engine is configured — semantic search will use the PHP fallback. Set SQLITE_VECTOR_BINARY to a sqlite-vector binary, or deploy the Docker image which embeds the engine.');
            }
        }

        $probe = null;

        if ($interactive && in_array($mode, ['local', 'external'], true) && $this->confirm('Test the database connection now?', true)) {
            $probe = $this->probeDatabase($database);
        }

        // --- Embeddings ---------------------------------------------------
        $preset = $interactive
            ? EmbeddingPreset::from((string) $this->choice('Embeddings provider for the knowledge base semantic search?', EmbeddingPreset::choices(), $this->detectEmbeddingPreset($env)))
            : null;

        $embeddings = null;

        if ($preset !== null && $preset !== EmbeddingPreset::None) {
            $embeddings = [
                'base_url' => $preset->baseUrl() ?? (string) $this->ask('Embeddings endpoint base URL'),
                'model' => $preset->model() ?? (string) $this->ask('Embeddings model'),
                'dimensions' => (string) ($preset->dimensions() ?? $this->ask('Embeddings vector dimensions', '1024')),
                'api_key' => (string) ($preset->defaultApiKey() ?? ($preset === EmbeddingPreset::Custom
                    ? $this->secret('Embeddings API key (optional)')
                    : $this->secret("{$preset->label()} API key")) ?? ''),
            ];
        } elseif ($preset === EmbeddingPreset::None && $this->hasEmbeddingsConfigured($env)) {
            $embeddings = $this->confirm('Clear the existing embeddings configuration?', false)
                ? ['base_url' => '', 'model' => '', 'dimensions' => '', 'api_key' => '']
                : null;
        }

        if ($embeddings !== null && $embeddings['base_url'] !== '' && $this->confirm('Test the embeddings endpoint now?', true)) {
            $this->probeEmbeddings($embeddings);
        }

        // --- Mail -----------------------------------------------------------
        $mailMode = $interactive
            ? $this->choice('How should outgoing mail (password resets, invitations, digests) be sent?', self::MAIL_MODES, $this->detectMailMode($env))
            : $this->detectMailMode($env);

        $mail = null;

        if ($mailMode === 'smtp') {
            $mail = [
                'host' => (string) $this->ask('SMTP host', $this->nullableEnvValue($env, 'MAIL_HOST') ?? '127.0.0.1'),
                'port' => (string) $this->ask('SMTP port', $this->nullableEnvValue($env, 'MAIL_PORT') ?? '587'),
                'username' => (string) $this->ask('SMTP username (leave empty if none)', $this->nullableEnvValue($env, 'MAIL_USERNAME') ?? ''),
                'password' => (string) ($this->secret('SMTP password (leave empty to keep the current one)') ?? ''),
                'from_address' => (string) $this->ask('"From" e-mail address', $this->nullableEnvValue($env, 'MAIL_FROM_ADDRESS') ?? 'hello@example.com'),
                'from_name' => (string) $this->ask('"From" display name', $this->nullableEnvValue($env, 'MAIL_FROM_NAME') ?? '${APP_NAME}'),
            ];

            $mail['password'] = $mail['password'] !== ''
                ? $mail['password']
                : (string) ($this->nullableEnvValue($env, 'MAIL_PASSWORD') ?? '');

            if ($interactive && $this->confirm('Send a test email now?', true)) {
                $this->probeMail($mail);
            }
        }

        // --- Application --------------------------------------------------
        $production = $interactive && $this->confirm('Configure for a public/production deployment?', false);

        if ($production) {
            $env->set('APP_ENV', 'production');
            $env->set('APP_DEBUG', 'false');
            $env->set('APP_URL', (string) $this->ask('Application URL', $env->get('APP_URL') ?? 'http://localhost:8080'));
        }

        // --- APP key ------------------------------------------------------
        $keyStatus = 'Kept the existing key.';

        if ($env->get('APP_KEY') === null || $env->get('APP_KEY') === '') {
            $env->set('APP_KEY', $this->generateAppKey());
            $keyStatus = 'Generated a new key.';
        } elseif ($interactive && $this->confirm('Generate a new application key?', false)) {
            $env->set('APP_KEY', $this->generateAppKey());
            $keyStatus = 'Generated a new key.';
        }

        // --- Recap & write ------------------------------------------------
        $this->applyDatabaseMode($env, $mode, $database);

        if ($embeddings !== null) {
            $env->set('KNOWLEDGE_EMBEDDINGS_BASE_URL', $embeddings['base_url']);
            $env->set('KNOWLEDGE_EMBEDDINGS_MODEL', $embeddings['model']);
            $env->set('KNOWLEDGE_EMBEDDINGS_DIMENSIONS', $embeddings['dimensions']);
            $env->set('KNOWLEDGE_EMBEDDINGS_API_KEY', $embeddings['api_key']);
        }

        $this->applyMailMode($env, $mailMode, $mail);

        $this->renderRecap($mode, $database, $preset, $embeddings, $mailMode, $mail, $production, $keyStatus);

        if ($interactive && ! $this->confirm('Write these settings to the .env file?', true)) {
            $this->components->info('No changes were written. Re-run taskr:install any time.');

            return self::SUCCESS;
        }

        $env->save();
        $this->components->info("Configuration written to {$path}.");

        // --- Optional post steps -----------------------------------------
        if (is_file($this->laravel->basePath('bootstrap/cache/config.php'))) {
            $this->call('config:clear');
        }

        $npm = (new ExecutableFinder)->find('npm', null, [getcwd(), $this->laravel->basePath()]);

        if ($interactive && $npm !== null && $this->confirm('Install npm dependencies and build the frontend now?', true)) {
            $this->runNpm($npm);
        } elseif ($npm === null) {
            $this->components->warn('npm was not found on this machine — run `npm install --ignore-scripts && npm run build` before serving the app.');
        }

        $migrated = false;

        if ($mode === 'bundled') {
            $this->components->info('Migrations will run automatically at container boot.');
        } elseif ($mode === 'sqlite') {
            if ($sqliteProbe !== null && $sqliteProbe['ok'] && $interactive && $this->confirm('Run the database migrations now?', true)) {
                $this->call('migrate', ['--force' => true]);
                $migrated = true;
            }
        } elseif ($probe !== null && $probe['ok'] && $probe['pgvector']) {
            if ($this->confirm('Run the database migrations now?', true)) {
                $this->call('migrate', ['--force' => true]);
                $migrated = true;
            }
        } elseif ($probe === null || ! $probe['ok']) {
            $this->components->warn('The database was not reachable — fix the connection and run `php artisan migrate --force` later.');
        } else {
            $this->components->warn('pgvector is missing — create the extension (see the README), then run `php artisan migrate --force`.');
        }

        $this->renderNextSteps($mode, $migrated);

        return self::SUCCESS;
    }

    // --- Database helpers ---------------------------------------------------

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string}  $database
     */
    private function applyDatabaseMode(EnvFile $env, string $mode, array $database): void
    {
        if ($mode === 'sqlite') {
            $env->set('DB_CONNECTION', 'sqlite');
            $env->set('DB_DATABASE', $database['database']);
            $env->commentOut('DB_HOST');
            $env->commentOut('DB_PORT');
            $env->commentOut('DB_USERNAME');
            $env->commentOut('DB_PASSWORD');
            // An active DB_URL would override the SQLite connection itself.
            $env->commentOut('DB_URL');
            $this->dropDatabaseProfiles($env);
        } elseif ($mode === 'external') {
            $env->set('DB_CONNECTION', 'pgsql');
            $this->setDatabaseProfile($env, 'external-db');
            $env->set('DB_HOST', $database['host']);
            $env->set('DB_PORT', $database['port']);
            $env->set('DB_DATABASE', $database['database']);
            $env->set('DB_USERNAME', $database['username']);
            $env->set('DB_PASSWORD', $database['password']);
        } elseif ($mode === 'local') {
            $env->set('DB_CONNECTION', 'pgsql');
            $this->setDatabaseProfile($env, 'bundled-db');
            $env->set('DB_HOST', '127.0.0.1');
            $env->set('DB_PORT', '5433');
            $env->set('DB_DATABASE', $database['database']);
            $env->set('DB_USERNAME', $database['username']);
            $env->set('DB_PASSWORD', $database['password']);
        } else {
            $env->set('DB_CONNECTION', 'pgsql');
            $this->setDatabaseProfile($env, 'bundled-db');
            $env->commentOut('DB_HOST');
            $env->commentOut('DB_PORT');
        }
    }

    /**
     * The compose profile of a database mode: the database profiles
     * (bundled-db, external-db) are replaced by the mode's own — the
     * delivered Compose gates the worker behind them — and any other
     * profile (e.g. diun) is kept.
     */
    private function setDatabaseProfile(EnvFile $env, string $profile): void
    {
        $profiles = array_filter(array_map('trim', explode(',', (string) $env->peek('COMPOSE_PROFILES'))));
        $kept = array_values(array_diff($profiles, ['bundled-db', 'external-db']));
        $kept[] = $profile;

        $env->set('COMPOSE_PROFILES', implode(',', array_values(array_unique($kept))));
    }

    /**
     * The single container needs no compose profile: drop the database ones
     * (bundled-db, external-db) and keep any other (e.g. diun), commenting
     * the line out when nothing survives. An already-commented line is
     * inert and left alone.
     */
    private function dropDatabaseProfiles(EnvFile $env): void
    {
        $active = $env->get('COMPOSE_PROFILES');

        if ($active === null) {
            return;
        }

        $profiles = array_filter(array_map('trim', explode(',', $active)));
        $kept = array_values(array_diff($profiles, ['bundled-db', 'external-db']));

        if ($kept === []) {
            $env->commentOut('COMPOSE_PROFILES');
        } else {
            $env->set('COMPOSE_PROFILES', implode(',', $kept));
        }
    }

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string}  $database
     * @return array{ok: bool, pgvector: bool, message: string}
     */
    private function probeDatabase(array $database): array
    {
        $result = $this->prober->probe($database);

        if ($result['ok'] && $result['pgvector']) {
            $this->components->info("Database connection successful — {$result['message']}");
        } elseif ($result['ok']) {
            $this->components->warn("Database reachable, but {$result['message']}");
        } else {
            $this->components->warn("Database connection failed: {$result['message']}");
        }

        return $result;
    }

    // --- Embeddings helpers -------------------------------------------------

    /**
     * @param  array{base_url: string, model: string, dimensions: string, api_key: string}  $embeddings
     */
    private function probeEmbeddings(array $embeddings): void
    {
        $previous = config('knowledge.embeddings');

        config()->set('knowledge.embeddings', [
            'base_url' => $embeddings['base_url'],
            'api_key' => $embeddings['api_key'],
            'model' => $embeddings['model'],
            'dimensions' => (int) $embeddings['dimensions'],
        ]);

        try {
            $vector = app(Embeddings::class)->embed('taskr install probe');

            $this->components->info('Embeddings endpoint successful — responded with a '.count($vector).'-dimensional vector.');
        } catch (RequestException $exception) {
            $this->components->warn('Embeddings endpoint test failed: '.$exception->getMessage());
        } catch (EmbeddingDimensionMismatch $exception) {
            $this->components->warn($exception->getMessage());
        } finally {
            config()->set('knowledge.embeddings', $previous);
        }
    }

    private function detectEmbeddingPreset(EnvFile $env): string
    {
        $baseUrl = $env->get('KNOWLEDGE_EMBEDDINGS_BASE_URL');

        foreach (EmbeddingPreset::cases() as $preset) {
            if ($preset->baseUrl() !== null && $preset->baseUrl() === $baseUrl) {
                return $preset->value;
            }
        }

        return EmbeddingPreset::None->value;
    }

    private function hasEmbeddingsConfigured(EnvFile $env): bool
    {
        return collect(['KNOWLEDGE_EMBEDDINGS_BASE_URL', 'KNOWLEDGE_EMBEDDINGS_MODEL', 'KNOWLEDGE_EMBEDDINGS_API_KEY'])
            ->map(fn (string $key): ?string => $env->get($key))
            ->contains(fn (?string $value): bool => $value !== null && $value !== '');
    }

    // --- Mail helpers ---------------------------------------------------------

    /**
     * @param  array{host: string, port: string, username: string, password: string, from_address: string, from_name: string}|null  $mail
     */
    private function applyMailMode(EnvFile $env, string $mode, ?array $mail): void
    {
        if ($mode === 'smtp' && $mail !== null) {
            $env->set('MAIL_MAILER', 'smtp');
            $env->set('MAIL_HOST', $mail['host']);
            $env->set('MAIL_PORT', $mail['port']);
            $env->set('MAIL_USERNAME', $mail['username'] !== '' ? $mail['username'] : 'null');
            $env->set('MAIL_PASSWORD', $mail['password'] !== '' ? $mail['password'] : 'null');
            $env->set('MAIL_FROM_ADDRESS', $mail['from_address']);
            $env->set('MAIL_FROM_NAME', $mail['from_name']);
        } else {
            $env->set('MAIL_MAILER', 'log');
        }
    }

    /**
     * @param  array{host: string, port: string, username: string, password: string, from_address: string, from_name: string}  $mail
     */
    private function probeMail(array $mail): void
    {
        $to = (string) $this->ask('Send the test email to which address?', $mail['from_address']);

        $result = $this->mailProber->probe($mail, $to);

        if ($result['ok']) {
            $this->components->info("Test e-mail sent — {$result['message']}");
        } else {
            $this->components->warn('Test e-mail failed: '.$result['message']);
        }
    }

    private function detectMailMode(EnvFile $env): string
    {
        return $env->get('MAIL_MAILER') === 'smtp' ? 'smtp' : 'log';
    }

    /**
     * Value of a key treating the literal "null" the same as absent — used
     * for MAIL_USERNAME/MAIL_PASSWORD, which .env.example sets to the bare
     * word "null" rather than leaving them empty.
     */
    private function nullableEnvValue(EnvFile $env, string $key): ?string
    {
        $value = $env->peek($key);

        return ($value === null || $value === '' || strtolower($value) === 'null') ? null : $value;
    }

    // --- Presentation ---------------------------------------------------------

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string}  $database
     * @param  array{base_url: string, model: string, dimensions: string, api_key: string}|null  $embeddings
     * @param  array{host: string, port: string, username: string, password: string, from_address: string, from_name: string}|null  $mail
     */
    private function renderRecap(string $mode, array $database, ?EmbeddingPreset $preset, ?array $embeddings, string $mailMode, ?array $mail, bool $production, string $keyStatus): void
    {
        $databaseTarget = match ($mode) {
            'sqlite' => "SQLite — {$database['database']} (embedded file, no server)",
            'bundled' => 'Docker — bundled PostgreSQL (compose profile bundled-db)',
            'local' => "Local — 127.0.0.1:5433/{$database['database']}",
            default => "{$database['host']}:{$database['port']}/{$database['database']}",
        };

        $embeddingsTarget = $embeddings === null
            ? 'Unchanged'
            : ($embeddings['base_url'] === '' ? 'Disabled (semantic search off)' : "{$embeddings['base_url']} — {$embeddings['model']} ({$embeddings['dimensions']} dimensions)");

        $mailTarget = $mailMode === 'smtp' && $mail !== null
            ? "SMTP — {$mail['host']}:{$mail['port']} (from {$mail['from_address']})"
            : 'Log only (no e-mail is actually delivered)';

        /** @var list<array{string, string}> $rows */
        $rows = [['Database', $databaseTarget]];

        // SQLite has no credentials to recap — and no PostgreSQL vocabulary.
        if ($mode !== 'sqlite') {
            $rows[] = ['DB username', $database['username']];
            $rows[] = ['DB password', $database['password'] === '' ? '(empty)' : str_repeat('●', 8)];
        }

        $rows[] = ['Embeddings', $embeddingsTarget];
        $rows[] = ['Embeddings API key', $embeddings === null || $embeddings['api_key'] === '' ? '(not set)' : str_repeat('●', 8)];
        $rows[] = ['Mail', $mailTarget];
        $rows[] = ['App environment', $production ? 'production (debug off)' : 'unchanged'];
        $rows[] = ['APP_KEY', $keyStatus];

        $this->table(['Setting', 'Value'], $rows);
    }

    private function renderNextSteps(string $mode, bool $migrationsDeferred): void
    {
        $steps = match ($mode) {
            'bundled' => ['docker compose up -d'],
            'local' => array_filter([
                'docker compose up -d postgres',
                $migrationsDeferred ? 'php artisan migrate --force' : null,
                'composer dev',
            ]),
            default => array_filter([
                $migrationsDeferred ? 'php artisan migrate --force' : null,
                'composer dev',
            ]),
        };

        $this->newLine();
        $this->components->info('TaskR is configured. Next steps:');

        foreach ($steps as $step) {
            $this->line("  <fg=green>➜</> {$step}");
        }

        // Coherent with the private mode (the default): the sign-up serves
        // the very first account only, which becomes the instance
        // administrator — the next ones arrive through workspace invitations.
        $this->line('  <fg=green>➜</> Open /register to create the first account: it becomes the instance administrator.');
        $this->line('  <fg=green>➜</> Then invite people from a workspace (Settings → Members); manage instance administrators with `php artisan taskr:admin <email>`.');
    }

    // --- Misc -----------------------------------------------------------------

    private function generateAppKey(): string
    {
        return 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'));
    }

    private function detectDatabaseMode(EnvFile $env): string
    {
        $connection = $env->get('DB_CONNECTION');

        // D1: the runtime default is SQLite — an absent connection means
        // SQLite, and an explicit sqlite connection already is the mode.
        if ($connection === null || $connection === '' || $connection === 'sqlite') {
            return 'sqlite';
        }

        $host = $env->get('DB_HOST');

        if ($host === null || $host === '') {
            return 'bundled';
        }

        if (in_array($host, ['127.0.0.1', 'localhost'], true) && (string) $env->get('DB_PORT') === '5433') {
            return 'local';
        }

        return 'external';
    }

    /**
     * The SQLite file path: an existing SQLite configuration keeps its own
     * path; anything else — a fresh template, a PostgreSQL database name
     * like "taskr" — gets the single-container default.
     */
    private function sqliteDatabasePath(EnvFile $env): string
    {
        if ($env->get('DB_CONNECTION') === 'sqlite') {
            $path = $env->get('DB_DATABASE');

            if ($path !== null && $path !== '') {
                return $path;
            }
        }

        return BootPlan::DEFAULT_DATABASE;
    }

    /**
     * Absolute form of the database path for the probe, resolved the way
     * the boot plan resolves it: relative paths live under the base path.
     */
    private function absoluteDatabasePath(string $database): string
    {
        if (str_starts_with($database, '/') || str_starts_with($database, ':')) {
            return $database;
        }

        return rtrim($this->laravel->basePath(), '/').'/'.$database;
    }

    private function runNpm(string $npm): void
    {
        foreach ([[$npm, 'install', '--ignore-scripts'], [$npm, 'run', 'build']] as $command) {
            $process = new Process($command, $this->laravel->basePath(), null, null, null);

            $exit = $process->run(function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });

            if ($exit !== 0) {
                $this->components->warn('A npm step failed — run `npm install && npm run build` manually before serving the app.');

                return;
            }
        }

        $this->components->info('Frontend dependencies installed and assets built.');
    }
}
