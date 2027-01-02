<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The Compose stack's contract, mode by mode: from a minimal environment,
 * `docker compose config` resolves to the single SQLite container by
 * default, and to the PostgreSQL piles behind their profiles. The runs
 * happen for real, in throwaway project directories with a generated .env
 * (the developer's own environment never takes part), and skip cleanly
 * where Docker is not installed. The rest pins what the file itself
 * promises for the single-container default.
 */
class DockerComposeTest extends TestCase
{
    /** @var list<string> The throwaway project directories, removed after each test. */
    private array $projectDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->projectDirectories as $directory) {
            File::deleteDirectory($directory);
        }

        parent::tearDown();
    }

    public function test_the_default_stack_is_a_single_sqlite_container(): void
    {
        $resolved = $this->resolvedConfig('none', $this->minimalEnvironment());

        $this->assertSame(['app'], array_keys($resolved['services']));
    }

    public function test_the_bundled_profile_reproduces_the_postgresql_stack(): void
    {
        $resolved = $this->resolvedConfig('bundled-db', [
            ...$this->minimalEnvironment(),
            'DB_CONNECTION=pgsql',
        ]);

        $this->assertSame(['app', 'postgres', 'worker'], array_keys($resolved['services']));

        $app = $resolved['services']['app'];

        // The bundled service's own name stays the default host: compose
        // cannot condition an interpolation on the connection, and every
        // .env that relies on the default (the shipped example) must keep
        // working unchanged.
        $this->assertSame('postgres', $app['environment']['DB_HOST']);
        $this->assertSame('5432', $app['environment']['DB_PORT']);

        // Waiting on the bundled database must not make it required: the
        // external mode resolves the same file without any postgres service.
        $this->assertSame('service_healthy', $app['depends_on']['postgres']['condition']);
        $this->assertFalse($app['depends_on']['postgres']['required']);
    }

    public function test_the_external_profile_brings_the_worker_without_the_bundled_database(): void
    {
        $resolved = $this->resolvedConfig('external-db', [
            ...$this->minimalEnvironment(),
            'DB_CONNECTION=pgsql',
            'DB_HOST=db.example.test',
            'DB_PORT=5432',
        ]);

        $this->assertSame(['app', 'worker'], array_keys($resolved['services']));

        // The dedicated worker keeps the shipped queue command, and starts
        // only once the web role is up (the web role runs the migrations).
        $worker = $resolved['services']['worker'];
        $this->assertSame(['php', 'artisan', 'queue:work', '--sleep=3', '--tries=3', '--max-time=3600'], $worker['command']);
        $this->assertSame('service_healthy', $worker['depends_on']['app']['condition']);
    }

    public function test_the_app_healthcheck_covers_both_database_modes_and_the_stop_is_graceful(): void
    {
        $app = $this->serviceSection('app');

        // SQLite runs every role in the one container: the health asks the
        // supervisor. PostgreSQL runs no supervisor here: it asks Octane,
        // as the split deployment always did. A plain `||` would hide a
        // degraded supervisor in SQLite, so the mode is tested explicitly,
        // from the connection the container itself sees (`$$` keeps the
        // variable for the container's own shell, out of compose's reach).
        $this->assertStringContainsString(
            'if [ "$${DB_CONNECTION:-sqlite}" = "sqlite" ]; then php artisan taskr:health; else php artisan octane:status; fi',
            $app
        );

        // The supervisor gives a role TASKR_STOP_TIMEOUT seconds (default 8)
        // to stop: the container's own grace period must be strictly longer,
        // or Docker kills the container before the supervisor decides.
        $this->assertSame(1, preg_match('/stop_grace_period: (\d+)s/', $app, $matches));
        $this->assertGreaterThan(8, (int) $matches[1]);

        // Cold start (migrations on a fresh volume) stays budgeted.
        $this->assertSame(1, preg_match('/start_period: (\d+)s/', $app, $matches));
        $this->assertGreaterThanOrEqual(20, (int) $matches[1]);
    }

    public function test_the_compose_file_ships_no_vector_variable_and_keeps_the_postgres_safeguards(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));

        // The vector engine is compiled into the image and on by default:
        // nothing in the stack file may require or mention a vector
        // variable — the .env stays the only overload channel.
        $this->assertDoesNotMatchRegularExpression('/SQLITE_VECTOR_/', $compose);

        // The bundled database stays opt-in behind its profile, and bound
        // to the host's loopback only.
        $postgres = $this->serviceSection('postgres');
        $this->assertStringContainsString('profiles: ["bundled-db"]', $postgres);
        $this->assertStringContainsString('"127.0.0.1:5433:5432"', $postgres);
    }

    /**
     * `docker compose config` over the real file, resolved in a throwaway
     * project with a generated .env holding exactly the given lines.
     *
     * @param  list<string>  $environmentLines
     * @return array<string, mixed> The resolved model.
     */
    private function resolvedConfig(string $profiles, array $environmentLines): array
    {
        $this->requireDockerCompose();

        $directory = $this->composeProject($environmentLines);

        $process = $this->composeConfig($directory, $profiles, $environmentLines);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        $resolved = json_decode($process->getOutput(), true);
        $this->assertIsArray($resolved);

        return $resolved;
    }

    /**
     * A throwaway Compose project: the real docker-compose.yml, a generated
     * .env holding exactly the given lines.
     *
     * @param  list<string>  $environmentLines
     */
    private function composeProject(array $environmentLines): string
    {
        $directory = sys_get_temp_dir().'/taskr-compose-'.bin2hex(random_bytes(4));
        mkdir($directory, 0777, true);
        $this->projectDirectories[] = $directory;

        File::copy(base_path('docker-compose.yml'), $directory.'/docker-compose.yml');
        File::put($directory.'/.env', implode("\n", $environmentLines)."\n");

        return $directory;
    }

    /**
     * Run `docker compose config` with a scrubbed environment, so the mode
     * under test is decided by the given arguments alone: the profile
     * switch travels explicitly (an unknown profile name activates nothing
     * — the measured neutral value for the SQLite default), every variable
     * the file interpolates is passed explicitly too (the compose default
     * when the generated .env does not carry it), and any other Compose
     * switch this process may carry is neutralized. Without this, the
     * developer's own .env — loaded with putenv() into the very process
     * running the test — would leak into the resolution.
     *
     * @param  list<string>  $arguments
     * @param  list<string>  $environmentLines
     */
    private function composeConfig(string $directory, string $profiles, array $environmentLines, array $arguments = ['--format', 'json']): Process
    {
        $process = new Process(
            ['docker', 'compose', '--project-directory', $directory, '-f', $directory.'/docker-compose.yml', 'config', ...$arguments],
            $directory,
            $this->composeEnvironment($profiles, $environmentLines),
            null,
            120,
        );
        $process->run();

        return $process;
    }

    /**
     * The environment one `config` run must see: the CLI's own variables,
     * the profile switch, and one explicit entry per variable the file
     * interpolates.
     *
     * @param  list<string>  $environmentLines
     * @return array<string, string>
     */
    private function composeEnvironment(string $profiles, array $environmentLines): array
    {
        $variables = [];
        foreach ($environmentLines as $line) {
            [$key, $value] = explode('=', $line, 2);
            $variables[$key] = $value;
        }

        $environment = [
            'PATH' => (string) getenv('PATH'),
            'HOME' => (string) getenv('HOME'),
            'COMPOSE_PROFILES' => $profiles,
        ];

        preg_match_all('/\$\{(\w+)(?::-[^}]*)?\}/', (string) file_get_contents(base_path('docker-compose.yml')), $placeholders);
        foreach (array_unique($placeholders[1]) as $variable) {
            $environment[$variable] = $variables[$variable] ?? '';
        }

        foreach (array_keys(getenv()) as $variable) {
            if (str_starts_with($variable, 'COMPOSE_') && ! isset($environment[$variable])) {
                $environment[$variable] = '';
            }
        }

        return $environment;
    }

    private function requireDockerCompose(): void
    {
        $probe = new Process(['docker', 'compose', 'version'], base_path(), ['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')], null, 30);
        $probe->run();

        if ($probe->getExitCode() !== 0) {
            $this->markTestSkipped('docker compose is not available.');
        }
    }

    /**
     * The minimal environment any deployment starts from: an application
     * key, and the realtime hub's secret. No database variable, no profile,
     * no vector variable.
     *
     * @return list<string>
     */
    private function minimalEnvironment(): array
    {
        return [
            'APP_KEY=base64:'.base64_encode(random_bytes(32)),
            'MERCURE_JWT_SECRET='.bin2hex(random_bytes(32)),
        ];
    }

    /**
     * The YAML block of a top-level service of the real file, from after
     * its `name:` line to the next service's.
     */
    private function serviceSection(string $service): string
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));

        $this->assertMatchesRegularExpression('/^  '.$service.':$/m', $compose);
        $this->assertSame(1, preg_match('/^  '.$service.':$(.*?)(?=^  \w+:$|^volumes:$)/ms', $compose, $matches));

        return $matches[1];
    }
}
