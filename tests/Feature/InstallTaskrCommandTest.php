<?php

namespace Tests\Feature;

use App\Support\DatabaseProber;
use App\Support\MailProber;
use App\Support\SqliteProber;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * taskr:install — the interactive installer: asks for the database setup and
 * the embeddings provider, writes them into the .env file (preserving every
 * untouched line), generates the APP_KEY when missing and defers or offers
 * the migrations depending on the chosen mode.
 */
class InstallTaskrCommandTest extends TestCase
{
    private string $envDir;

    private string $envPath;

    protected function setUp(): void
    {
        parent::setUp();

        // Isolate the install target: a temp .env copied from the real
        // .env.example, wired as the application's environment file so the
        // command never touches the developer's .env.
        $this->envDir = sys_get_temp_dir().'/taskr-install-test-'.uniqid();
        mkdir($this->envDir, 0777, true);
        $this->envPath = $this->envDir.'/.env';
        copy(base_path('.env.example'), $this->envPath);

        $this->app->useEnvironmentPath($this->envDir);
        $this->app->loadEnvironmentFrom('.env');
    }

    protected function tearDown(): void
    {
        @unlink($this->envPath);
        @rmdir($this->envDir);

        parent::tearDown();
    }

    /**
     * @param  array{ok: bool, pgvector?: bool, message?: string}  $result
     */
    private function fakeProber(array $result): void
    {
        $result = ['ok' => $result['ok'], 'pgvector' => $result['pgvector'] ?? false, 'message' => $result['message'] ?? 'fake probe'];

        $prober = new class($result) extends DatabaseProber
        {
            /** @param array{ok: bool, pgvector: bool, message: string} $result */
            public function __construct(private readonly array $result) {}

            public function probe(array $parameters): array
            {
                return $this->result;
            }
        };

        $this->instance(DatabaseProber::class, $prober);
    }

    /**
     * @param  array{driver?: bool, ok?: bool, message?: string}  $result
     */
    private function fakeSqliteProber(array $result = []): void
    {
        $result = ['driver' => $result['driver'] ?? true, 'ok' => $result['ok'] ?? true, 'message' => $result['message'] ?? 'fake sqlite probe'];

        $prober = new class($result) extends SqliteProber
        {
            /** @param array{driver: bool, ok: bool, message: string} $result */
            public function __construct(private readonly array $result) {}

            public function probe(string $database): array
            {
                return $this->result;
            }
        };

        $this->instance(SqliteProber::class, $prober);
    }

    /** Fake embeddings response; defaults to the Mistral preset dimensions. */
    private function fakeEmbeddingResponse(int $dimensions = 1024): void
    {
        Http::fake([
            'api.mistral.ai/v1/embeddings' => Http::response([
                'data' => [
                    ['embedding' => array_fill(0, $dimensions, 0.1)],
                ],
            ]),
        ]);
    }

    /**
     * @param  array{ok: bool, message?: string}  $result
     */
    private function fakeMailProber(array $result): void
    {
        $result = ['ok' => $result['ok'], 'message' => $result['message'] ?? 'fake probe'];

        $prober = new class($result) extends MailProber
        {
            /** @param array{ok: bool, message: string} $result */
            public function __construct(private readonly array $result) {}

            public function probe(array $parameters, string $to): array
            {
                return $this->result;
            }
        };

        $this->instance(MailProber::class, $prober);
    }

    public function test_local_dev_mode_with_mistral_preset_configures_env_embeddings_and_app_key(): void
    {
        $this->fakeProber(['ok' => true, 'pgvector' => true]);
        $this->fakeEmbeddingResponse();

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'local')
            ->expectsQuestion('Database name', 'taskr')
            ->expectsQuestion('Database user', 'postgres')
            ->expectsQuestion('Database password (leave empty to keep the current one)', 'root')
            ->expectsConfirmation('Test the database connection now?', 'yes')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'mistral')
            ->expectsQuestion('Mistral API key', 'sk-mistral-test')
            ->expectsConfirmation('Test the embeddings endpoint now?', 'yes')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->expectsConfirmation('Run the database migrations now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertStringContainsString("\nDB_HOST=127.0.0.1\n", $env);
        $this->assertStringContainsString("\nDB_PORT=5433\n", $env);
        $this->assertMatchesRegularExpression('/^DB_CONNECTION=pgsql$/m', $env);
        $this->assertMatchesRegularExpression('/^COMPOSE_PROFILES=.*bundled-db/m', $env);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_BASE_URL=https://api.mistral.ai/v1\n", $env);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_MODEL=mistral-embed\n", $env);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_DIMENSIONS=1024\n", $env);
        $this->assertStringContainsString('KNOWLEDGE_EMBEDDINGS_API_KEY=', $env);
        $this->assertMatchesRegularExpression('/^APP_KEY=base64:[A-Za-z0-9+\/=]+$/m', $env);
        // Untouched lines survive.
        $this->assertStringContainsString('APP_NAME=TaskR', $env);
    }

    public function test_bundled_docker_mode_keeps_db_host_commented_and_defers_migrations(): void
    {
        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->expectsOutputToContain('Migrations will run automatically at container boot.')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertMatchesRegularExpression('/^# DB_HOST=/m', $env);
        $this->assertMatchesRegularExpression('/^# DB_PORT=/m', $env);
        $this->assertMatchesRegularExpression('/^DB_CONNECTION=pgsql$/m', $env);
        $this->assertMatchesRegularExpression('/^COMPOSE_PROFILES=.*bundled-db/m', $env);
        $this->assertStringContainsString('KNOWLEDGE_EMBEDDINGS_BASE_URL=', $env);
        $this->assertStringContainsString('KNOWLEDGE_EMBEDDINGS_MODEL=', $env);
        $this->assertMatchesRegularExpression('/^APP_KEY=base64:/m', $env);
    }

    public function test_external_database_mode_writes_credentials_and_starts_the_dedicated_worker_profile(): void
    {
        $this->fakeProber(['ok' => true, 'pgvector' => true]);

        // An unrelated profile (diun) must survive the mode switch; the
        // bundled database profile must not.
        file_put_contents($this->envPath, str_replace(
            "# COMPOSE_PROFILES=bundled-db\n",
            "COMPOSE_PROFILES=bundled-db,diun\n",
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'external')
            ->expectsQuestion('Database host', 'db.example.com')
            ->expectsQuestion('Database port', '5432')
            ->expectsQuestion('Database name', 'taskr_prod')
            ->expectsQuestion('Database user', 'taskr')
            ->expectsQuestion('Database password (leave empty to keep the current one)', 's3cr3t!')
            ->expectsConfirmation('Test the database connection now?', 'yes')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'yes')
            ->expectsQuestion('Application URL', 'https://taskr.example.com')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->expectsConfirmation('Run the database migrations now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertStringContainsString("\nDB_HOST=db.example.com\n", $env);
        $this->assertStringContainsString("\nDB_PORT=5432\n", $env);
        $this->assertMatchesRegularExpression('/^DB_CONNECTION=pgsql$/m', $env);
        $this->assertStringContainsString("\nDB_DATABASE=taskr_prod\n", $env);
        $this->assertStringContainsString("\nDB_USERNAME=taskr\n", $env);
        $this->assertStringContainsString("DB_PASSWORD='s3cr3t!'", $env);
        $this->assertMatchesRegularExpression('/^COMPOSE_PROFILES=diun,external-db$/m', $env);
        $this->assertStringContainsString("\nAPP_ENV=production\n", $env);
        $this->assertStringContainsString("\nAPP_DEBUG=false\n", $env);
        $this->assertStringContainsString("\nAPP_URL=https://taskr.example.com\n", $env);
    }

    public function test_failing_database_probe_warns_and_never_offers_migrations(): void
    {
        $this->fakeProber(['ok' => false, 'message' => 'connection refused']);

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'external')
            ->expectsQuestion('Database host', 'db.example.com')
            ->expectsQuestion('Database port', '5432')
            ->expectsQuestion('Database name', 'taskr')
            ->expectsQuestion('Database user', 'postgres')
            ->expectsQuestion('Database password (leave empty to keep the current one)', 'secret')
            ->expectsConfirmation('Test the database connection now?', 'yes')
            ->expectsOutputToContain('connection refused')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertStringContainsString("\nDB_HOST=db.example.com\n", $env);
        $this->assertMatchesRegularExpression('/^COMPOSE_PROFILES=external-db\b/m', $env);
    }

    public function test_embeddings_dimension_mismatch_is_reported_as_a_warning(): void
    {
        $this->fakeEmbeddingResponse(3);

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'mistral')
            ->expectsQuestion('Mistral API key', 'sk-mistral-test')
            ->expectsConfirmation('Test the embeddings endpoint now?', 'yes')
            ->expectsOutputToContain('KNOWLEDGE_EMBEDDINGS_DIMENSIONS')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_DIMENSIONS=1024\n", $env);
    }

    public function test_declining_the_recap_leaves_the_env_file_untouched(): void
    {
        $before = file_get_contents($this->envPath);

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'no')
            ->assertSuccessful();

        $this->assertSame($before, file_get_contents($this->envPath), 'Declining the recap must not write anything.');
    }

    public function test_custom_preset_asks_for_and_writes_every_setting(): void
    {
        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'custom')
            ->expectsQuestion('Embeddings endpoint base URL', 'http://localhost:8000/v1')
            ->expectsQuestion('Embeddings model', 'qwen3-embedding')
            ->expectsQuestion('Embeddings vector dimensions', '1024')
            ->expectsQuestion('Embeddings API key (optional)', 'local-key')
            ->expectsConfirmation('Test the embeddings endpoint now?', 'no')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_BASE_URL=http://localhost:8000/v1\n", $env);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_MODEL=qwen3-embedding\n", $env);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_DIMENSIONS=1024\n", $env);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_API_KEY=local-key\n", $env);
    }

    public function test_choosing_none_clears_an_existing_embeddings_configuration_when_confirmed(): void
    {
        file_put_contents($this->envPath, str_replace(
            ["KNOWLEDGE_EMBEDDINGS_BASE_URL=\n", "KNOWLEDGE_EMBEDDINGS_API_KEY=\n", "KNOWLEDGE_EMBEDDINGS_MODEL=\n"],
            ["KNOWLEDGE_EMBEDDINGS_BASE_URL=https://api.mistral.ai/v1\n", "KNOWLEDGE_EMBEDDINGS_API_KEY=old-key\n", "KNOWLEDGE_EMBEDDINGS_MODEL=mistral-embed\n"],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsConfirmation('Clear the existing embeddings configuration?', 'yes')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_BASE_URL=\n", $env);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_API_KEY=\n", $env);
        $this->assertStringContainsString("\nKNOWLEDGE_EMBEDDINGS_MODEL=\n", $env);
    }

    public function test_existing_app_key_is_kept_unless_regeneration_is_confirmed(): void
    {
        file_put_contents($this->envPath, str_replace(
            "APP_KEY=\n",
            "APP_KEY=base64:existingkeyexistingkeyexistingkeyexist=\n",
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Generate a new application key?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();

        $this->assertStringContainsString(
            "APP_KEY=base64:existingkeyexistingkeyexistingkeyexist=\n",
            (string) file_get_contents($this->envPath),
        );
    }

    public function test_non_interactive_run_on_the_shipped_template_defaults_to_sqlite(): void
    {
        $this->fakeSqliteProber();

        // An unedited copy of .env.example must target SQLite by default.
        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertMatchesRegularExpression('/^DB_CONNECTION=sqlite$/m', $env);
        $this->assertMatchesRegularExpression('/^DB_DATABASE=storage\/database\.sqlite$/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^COMPOSE_PROFILES=/m', $env);
        $this->assertMatchesRegularExpression('/^APP_KEY=base64:/m', $env);
        $this->assertStringContainsString('KNOWLEDGE_EMBEDDINGS_BASE_URL=', $env);
        $this->assertStringContainsString("\nMAIL_MAILER=log\n", $env);
    }

    public function test_smtp_mode_writes_host_port_credentials_and_from_identity(): void
    {
        $this->fakeMailProber(['ok' => true]);

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'smtp')
            ->expectsQuestion('SMTP host', 'smtp.example.com')
            ->expectsQuestion('SMTP port', '587')
            ->expectsQuestion('SMTP username (leave empty if none)', 'taskr@example.com')
            ->expectsQuestion('SMTP password (leave empty to keep the current one)', 's3cr3t!')
            ->expectsQuestion('"From" e-mail address', 'noreply@example.com')
            ->expectsQuestion('"From" display name', 'TaskR')
            ->expectsConfirmation('Send a test email now?', 'yes')
            ->expectsQuestion('Send the test email to which address?', 'noreply@example.com')
            ->expectsOutputToContain('Test e-mail sent')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertStringContainsString("\nMAIL_MAILER=smtp\n", $env);
        $this->assertStringContainsString("\nMAIL_HOST=smtp.example.com\n", $env);
        $this->assertStringContainsString("\nMAIL_PORT=587\n", $env);
        $this->assertStringContainsString("\nMAIL_USERNAME=taskr@example.com\n", $env);
        $this->assertStringContainsString("MAIL_PASSWORD='s3cr3t!'", $env);
        $this->assertStringContainsString("\nMAIL_FROM_ADDRESS=noreply@example.com\n", $env);
        $this->assertStringContainsString("\nMAIL_FROM_NAME=TaskR\n", $env);
    }

    public function test_log_mode_skips_smtp_questions_and_keeps_mail_mailer_as_log(): void
    {
        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertStringContainsString("\nMAIL_MAILER=log\n", $env);
    }

    public function test_declining_the_mail_test_skips_sending(): void
    {
        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'smtp')
            ->expectsQuestion('SMTP host', 'smtp.example.com')
            ->expectsQuestion('SMTP port', '587')
            ->expectsQuestion('SMTP username (leave empty if none)', '')
            ->expectsQuestion('SMTP password (leave empty to keep the current one)', '')
            ->expectsQuestion('"From" e-mail address', 'noreply@example.com')
            ->expectsQuestion('"From" display name', 'TaskR')
            ->expectsConfirmation('Send a test email now?', 'no')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();
    }

    public function test_failing_mail_test_is_reported_as_a_warning(): void
    {
        $this->fakeMailProber(['ok' => false, 'message' => 'Connection could not be established.']);

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'smtp')
            ->expectsQuestion('SMTP host', 'smtp.example.com')
            ->expectsQuestion('SMTP port', '587')
            ->expectsQuestion('SMTP username (leave empty if none)', '')
            ->expectsQuestion('SMTP password (leave empty to keep the current one)', '')
            ->expectsQuestion('"From" e-mail address', 'noreply@example.com')
            ->expectsQuestion('"From" display name', 'TaskR')
            ->expectsConfirmation('Send a test email now?', 'yes')
            ->expectsQuestion('Send the test email to which address?', 'noreply@example.com')
            ->expectsOutputToContain('Connection could not be established.')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();
    }

    public function test_existing_smtp_password_is_kept_when_left_blank(): void
    {
        file_put_contents($this->envPath, str_replace(
            "MAIL_PASSWORD=null\n",
            "MAIL_PASSWORD=existing-secret\n",
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'bundled')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'smtp')
            ->expectsQuestion('SMTP host', 'smtp.example.com')
            ->expectsQuestion('SMTP port', '587')
            ->expectsQuestion('SMTP username (leave empty if none)', '')
            ->expectsQuestion('SMTP password (leave empty to keep the current one)', '')
            ->expectsQuestion('"From" e-mail address', 'noreply@example.com')
            ->expectsQuestion('"From" display name', 'TaskR')
            ->expectsConfirmation('Send a test email now?', 'no')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertStringContainsString("\nMAIL_PASSWORD=existing-secret\n", $env);
    }

    public function test_non_interactive_run_without_db_connection_defaults_to_sqlite(): void
    {
        $this->fakeSqliteProber();

        // D1: no active DB_CONNECTION means the runtime default — SQLite.
        file_put_contents($this->envPath, str_replace(
            "DB_CONNECTION=sqlite\n",
            "# DB_CONNECTION=sqlite\n",
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertMatchesRegularExpression('/^DB_CONNECTION=sqlite$/m', $env);
        $this->assertMatchesRegularExpression('/^DB_DATABASE=storage\/database\.sqlite$/m', $env);
        $this->assertMatchesRegularExpression('/^APP_KEY=base64:/m', $env);
    }

    public function test_interactive_run_offers_sqlite_as_a_choice_and_writes_its_configuration(): void
    {
        $this->fakeSqliteProber();

        $this->artisan('taskr:install')
            ->expectsChoice('Where will the database run?', 'sqlite', [
                'sqlite' => 'SQLite — embedded file, no database server',
                'bundled' => 'Docker — bundled PostgreSQL (compose profile bundled-db)',
                'local' => 'Local development — app on the host, bundled PostgreSQL (127.0.0.1:5433)',
                'external' => 'External / managed PostgreSQL',
            ], true)
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->expectsConfirmation('Run the database migrations now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertMatchesRegularExpression('/^DB_CONNECTION=sqlite$/m', $env);
        $this->assertMatchesRegularExpression('/^DB_DATABASE=storage\/database\.sqlite$/m', $env);
    }

    public function test_existing_sqlite_env_keeps_its_database_path(): void
    {
        $this->fakeSqliteProber();

        $custom = $this->envDir.'/custom.sqlite';

        file_put_contents($this->envPath, str_replace(
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE=storage/database.sqlite\n"],
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE={$custom}\n"],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->doesntExpectOutputToContain('Migrations will run automatically at container boot')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertMatchesRegularExpression('/^DB_CONNECTION=sqlite$/m', $env);
        $this->assertStringContainsString("\nDB_DATABASE={$custom}\n", $env);
    }

    public function test_existing_pgsql_env_without_host_keeps_the_bundled_mode(): void
    {
        // Self-constructed rather than read from the template: the guard
        // must survive the template's own default flipping to SQLite.
        file_put_contents($this->envPath, str_replace(
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE=storage/database.sqlite\n"],
            ["DB_CONNECTION=pgsql\n", "DB_DATABASE=taskr\n"],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        $this->assertMatchesRegularExpression('/^DB_CONNECTION=pgsql$/m', $env);
        $this->assertMatchesRegularExpression('/^COMPOSE_PROFILES=.*bundled-db/m', $env);
        $this->assertMatchesRegularExpression('/^# DB_HOST=/m', $env);
    }

    public function test_sqlite_probe_creates_the_database_file_when_absent(): void
    {
        $directory = sys_get_temp_dir().'/taskr-sqlite-probe-'.uniqid();
        mkdir($directory, 0777, true);
        $database = $directory.'/database.sqlite';

        file_put_contents($this->envPath, str_replace(
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE=storage/database.sqlite\n"],
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE={$database}\n"],
            (string) file_get_contents($this->envPath),
        ));

        try {
            $this->artisan('taskr:install', ['--no-interaction' => true])
                ->assertSuccessful();

            $this->assertFileExists($database);
            $this->assertStringContainsString("\nDB_DATABASE={$database}\n", (string) file_get_contents($this->envPath));
        } finally {
            @unlink($database);
            @rmdir($directory);
        }
    }

    public function test_missing_pdo_sqlite_driver_stops_the_install_with_an_explicit_message(): void
    {
        $this->fakeSqliteProber([
            'driver' => false,
            'ok' => false,
            'message' => 'The pdo_sqlite PHP extension is missing — enable it and re-run the installer.',
        ]);

        file_put_contents($this->envPath, str_replace(
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE=storage/database.sqlite\n"],
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE={$this->envDir}/database.sqlite\n"],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->expectsOutputToContain('pdo_sqlite')
            ->assertFailed();

        // The stop happens before anything is written back.
        $this->assertMatchesRegularExpression('/^APP_KEY=$/m', (string) file_get_contents($this->envPath));
    }

    public function test_sqlite_mode_never_runs_the_pgsql_probe(): void
    {
        $this->fakeSqliteProber();

        $prober = new class extends DatabaseProber
        {
            /** @var list<array{host: string, port: string|int, database: string, username: string, password: string}> */
            public array $calls = [];

            public function probe(array $parameters): array
            {
                $this->calls[] = $parameters;

                return ['ok' => true, 'pgvector' => true, 'message' => 'pgsql probe ran'];
            }
        };

        $this->instance(DatabaseProber::class, $prober);

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'sqlite')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->expectsConfirmation('Run the database migrations now?', 'no')
            ->assertSuccessful();

        $this->assertSame([], $prober->calls);
    }

    public function test_sqlite_mode_comments_out_postgresql_only_variables(): void
    {
        $this->fakeSqliteProber();

        file_put_contents($this->envPath, str_replace(
            [
                "DB_CONNECTION=sqlite\n",
                "DB_DATABASE=storage/database.sqlite\n",
                "# DB_URL=postgres://user:password@host:5432/taskr?sslmode=require\n",
            ],
            [
                "DB_CONNECTION=sqlite\n",
                "DB_DATABASE={$this->envDir}/database.sqlite\n",
                "DB_URL=postgres://user:password@host:5432/taskr?sslmode=require\n",
            ],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        // No active PostgreSQL-only variable may survive; the template
        // ships commented twins of some lines, so absence of an active
        // line is the assertion that means something.
        $this->assertDoesNotMatchRegularExpression('/^DB_HOST=/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^DB_PORT=/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^DB_USERNAME=/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^DB_PASSWORD=/m', $env);
        // An active DB_URL would override the SQLite connection itself.
        $this->assertMatchesRegularExpression('/^# DB_URL=/m', $env);
        // Commented in place, not deleted.
        $this->assertMatchesRegularExpression('/^# DB_USERNAME=/m', $env);
        $this->assertMatchesRegularExpression('/^# DB_PASSWORD=/m', $env);
    }

    public function test_sqlite_mode_drops_database_profiles_and_keeps_the_others(): void
    {
        $this->fakeSqliteProber();

        file_put_contents($this->envPath, str_replace(
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE=storage/database.sqlite\n", "# COMPOSE_PROFILES=bundled-db\n"],
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE={$this->envDir}/database.sqlite\n", "COMPOSE_PROFILES=bundled-db,diun\n"],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->assertSuccessful();

        $this->assertMatchesRegularExpression('/^COMPOSE_PROFILES=diun$/m', (string) file_get_contents($this->envPath));
    }

    public function test_sqlite_mode_comments_out_compose_profiles_when_none_survives(): void
    {
        $this->fakeSqliteProber();

        file_put_contents($this->envPath, str_replace(
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE=storage/database.sqlite\n"],
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE={$this->envDir}/database.sqlite\n"],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->assertSuccessful();

        // The template also ships a commented example line: what matters
        // is that no active COMPOSE_PROFILES line survives.
        $this->assertDoesNotMatchRegularExpression('/^COMPOSE_PROFILES=/m', (string) file_get_contents($this->envPath));
    }

    public function test_sqlite_mode_messages_mention_neither_postgresql_nor_pgvector(): void
    {
        $this->fakeSqliteProber();

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'sqlite')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->expectsConfirmation('Run the database migrations now?', 'no')
            ->expectsOutputToContain('SQLite')
            ->doesntExpectOutputToContain('PostgreSQL')
            ->doesntExpectOutputToContain('pgvector')
            ->doesntExpectOutputToContain('DB username')
            ->assertSuccessful();
    }

    public function test_sqlite_mode_without_vector_engine_notices_the_php_fallback(): void
    {
        $this->fakeSqliteProber();

        file_put_contents($this->envPath, str_replace(
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE=storage/database.sqlite\n"],
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE={$this->envDir}/database.sqlite\n"],
            (string) file_get_contents($this->envPath),
        ));

        // The template ships SQLITE_VECTOR_BINARY empty and this machine
        // runs no preloaded engine module: the fallback must be announced.
        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->expectsOutputToContain('PHP fallback')
            ->assertSuccessful();
    }

    public function test_sqlite_mode_with_vector_binary_configured_stays_silent_about_the_fallback(): void
    {
        $this->fakeSqliteProber();

        file_put_contents($this->envPath, str_replace(
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE=storage/database.sqlite\n", "SQLITE_VECTOR_BINARY=\n"],
            ["DB_CONNECTION=sqlite\n", "DB_DATABASE={$this->envDir}/database.sqlite\n", "SQLITE_VECTOR_BINARY=/tmp/vector.so\n"],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install', ['--no-interaction' => true])
            ->doesntExpectOutputToContain('PHP fallback')
            ->assertSuccessful();
    }

    public function test_switching_from_pgsql_to_sqlite_replaces_the_database_name_and_comments_out_credentials(): void
    {
        $this->fakeSqliteProber();

        // A PostgreSQL environment, as the bundled mode leaves it.
        file_put_contents($this->envPath, str_replace(
            [
                "DB_CONNECTION=sqlite\n",
                "DB_DATABASE=storage/database.sqlite\n",
                "# DB_USERNAME=postgres\n",
                "# DB_PASSWORD=root\n",
            ],
            [
                "DB_CONNECTION=pgsql\n",
                "DB_DATABASE=taskr\n",
                "DB_USERNAME=postgres\n",
                "DB_PASSWORD=root\n",
            ],
            (string) file_get_contents($this->envPath),
        ));

        $this->artisan('taskr:install')
            ->expectsQuestion('Where will the database run?', 'sqlite')
            ->expectsQuestion('Embeddings provider for the knowledge base semantic search?', 'none')
            ->expectsQuestion('How should outgoing mail (password resets, invitations, digests) be sent?', 'log')
            ->expectsConfirmation('Configure for a public/production deployment?', 'no')
            ->expectsConfirmation('Write these settings to the .env file?', 'yes')
            ->expectsConfirmation('Install npm dependencies and build the frontend now?', 'no')
            ->expectsConfirmation('Run the database migrations now?', 'no')
            ->assertSuccessful();

        $env = file_get_contents($this->envPath);

        // The PostgreSQL database name must not become the SQLite file.
        $this->assertMatchesRegularExpression('/^DB_CONNECTION=sqlite$/m', $env);
        $this->assertMatchesRegularExpression('/^DB_DATABASE=storage\/database\.sqlite$/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^DB_USERNAME=/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^DB_PASSWORD=/m', $env);
        $this->assertDoesNotMatchRegularExpression('/^COMPOSE_PROFILES=/m', $env);
    }
}
