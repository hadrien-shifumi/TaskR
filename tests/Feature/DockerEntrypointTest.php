<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * docker/entrypoint.sh as the image runs it — under dash, from /app, with
 * `php` and `chown` replaced by fakes that record what they were asked.
 * The script owns no decision: it executes the boot plan the application
 * prints, in order, and reacts to a stop signal while it does.
 */
class DockerEntrypointTest extends TestCase
{
    private const array WEB_COMMAND = ['php', 'artisan', 'octane:frankenphp', '--host=0.0.0.0', '--port=8080'];

    private const array CACHES = ['config:cache', 'route:cache', 'view:cache', 'event:cache'];

    private string $root;

    private string $appDirectory;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/taskr-entrypoint-'.bin2hex(random_bytes(4));
        $this->appDirectory = $this->root.'/app';
        $this->log = $this->root.'/calls.log';
        mkdir($this->appDirectory, 0775, true);
        mkdir($this->root.'/bin');

        // The image's script, relocated: its app directory and its preflight
        // are the only things tied to the image.
        $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
        $entrypoint = str_replace(['cd /app', '/usr/local/bin/preflight.sh'], ['cd "$TASKR_TEST_APP"', '"$TASKR_TEST_PREFLIGHT"'], $entrypoint);
        $this->assertStringNotContainsString('/usr/local/bin/preflight.sh', $entrypoint);
        file_put_contents($this->root.'/entrypoint.sh', $entrypoint);

        file_put_contents($this->root.'/preflight.sh', "#!/bin/sh\necho preflight >> \"\$TASKR_TEST_LOG\"\n");

        // chown: the test host has no www-data account; the script must not
        // care, the image does the real one.
        file_put_contents($this->root.'/bin/chown', "#!/bin/sh\nexit 0\n");

        // php: records every invocation, answers the way the boot plan
        // would. The plan itself is read from a file the test writes. A
        // default the plan exported shows up once, as the first line of
        // the first call that sees it.
        file_put_contents($this->root.'/bin/php', <<<'SH'
#!/bin/sh
if [ -n "${TASKR_TEST_EXPORTED:-}" ] && [ ! -f "$TASKR_TEST_ROOT/export-seen" ]; then
    : > "$TASKR_TEST_ROOT/export-seen"
    echo "exported TASKR_TEST_EXPORTED=$TASKR_TEST_EXPORTED" >> "$TASKR_TEST_LOG"
fi
echo "php $*" >> "$TASKR_TEST_LOG"
case "$2" in
    taskr:boot-plan) cat "$TASKR_TEST_PLAN"; exit "${TASKR_TEST_PLAN_EXIT:-0}" ;;
    db:monitor)
        attempts=$(cat "$TASKR_TEST_DB_MONITOR_ATTEMPTS" 2> /dev/null || echo 0)
        attempts=$((attempts + 1))
        echo "$attempts" > "$TASKR_TEST_DB_MONITOR_ATTEMPTS"
        [ "$attempts" -ge "${TASKR_TEST_DB_MONITOR_OK_AT:-999999}" ] && exit 0
        exit 1 ;;
    taskr:supervise) exit 0 ;;
esac
exit "${TASKR_TEST_PHP_EXIT:-0}"
SH
        );

        foreach ([$this->root.'/preflight.sh', $this->root.'/bin/chown', $this->root.'/bin/php'] as $script) {
            chmod($script, 0755);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_the_sqlite_plan_boots_without_waiting_for_postgresql_and_hands_over_to_the_supervisor(): void
    {
        $this->plan([
            'WAIT_FOR_DATABASE' => '',
            'PREPARE_DATABASE' => '/app/storage/database.sqlite',
            'RUN_MIGRATIONS' => '1',
            'SUPERVISE' => '1',
            'EXPORT_TASKR_TEST_EXPORTED' => 'from-plan',
        ]);

        $process = $this->runEntrypoint(self::WEB_COMMAND);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([
            'preflight',
            'php artisan taskr:boot-plan -- php artisan octane:frankenphp --host=0.0.0.0 --port=8080',
            // The defaults the plan exports reach every step after it.
            'exported TASKR_TEST_EXPORTED=from-plan',
            'php artisan taskr:prepare-database /app/storage/database.sqlite',
            'php artisan migrate --force',
            ...self::caches(),
            'php artisan taskr:supervise -- php artisan octane:frankenphp --host=0.0.0.0 --port=8080',
        ], $this->calls());

        $this->assertDirectoryExists($this->appDirectory.'/storage/framework/cache/data');
        $this->assertDirectoryExists($this->appDirectory.'/bootstrap/cache');
    }

    public function test_the_postgresql_plan_waits_for_the_configured_connection_then_execs_the_command(): void
    {
        $this->plan(['WAIT_FOR_DATABASE' => 'pgsql', 'PREPARE_DATABASE' => '', 'RUN_MIGRATIONS' => '1', 'SUPERVISE' => '0'], databaseOkAtAttempt: 3);

        $process = $this->runEntrypoint(self::WEB_COMMAND);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([
            'preflight',
            'php artisan taskr:boot-plan -- php artisan octane:frankenphp --host=0.0.0.0 --port=8080',
            'php artisan db:monitor --databases=pgsql',
            'php artisan db:monitor --databases=pgsql',
            'php artisan db:monitor --databases=pgsql',
            'php artisan migrate --force',
            ...self::caches(),
            'php artisan octane:frankenphp --host=0.0.0.0 --port=8080',
        ], $this->calls());

        $this->assertStringContainsString('Waiting for database', $process->getOutput());
    }

    public function test_a_postgresql_worker_neither_migrates_nor_supervises(): void
    {
        $this->plan(['WAIT_FOR_DATABASE' => 'pgsql', 'PREPARE_DATABASE' => '', 'RUN_MIGRATIONS' => '0', 'SUPERVISE' => '0'], databaseOkAtAttempt: 1);

        $process = $this->runEntrypoint(['php', 'artisan', 'queue:work', '--sleep=3']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame([
            'preflight',
            'php artisan taskr:boot-plan -- php artisan queue:work --sleep=3',
            'php artisan db:monitor --databases=pgsql',
            ...self::caches(),
            'php artisan queue:work --sleep=3',
        ], $this->calls());
    }

    public function test_the_wait_targets_the_connection_the_plan_names(): void
    {
        $this->plan(['WAIT_FOR_DATABASE' => 'mysql', 'PREPARE_DATABASE' => '', 'RUN_MIGRATIONS' => '0', 'SUPERVISE' => '0'], databaseOkAtAttempt: 1);

        $this->runEntrypoint(self::WEB_COMMAND);

        $this->assertContains('php artisan db:monitor --databases=mysql', $this->calls());
    }

    public function test_the_wait_gives_up_after_thirty_attempts(): void
    {
        $this->plan(['WAIT_FOR_DATABASE' => 'pgsql', 'PREPARE_DATABASE' => '', 'RUN_MIGRATIONS' => '1', 'SUPERVISE' => '0']);
        // The real sleep would make the test a minute long; the count is what matters.
        file_put_contents($this->root.'/bin/sleep', "#!/bin/sh\nexit 0\n");
        chmod($this->root.'/bin/sleep', 0755);

        $process = $this->runEntrypoint(self::WEB_COMMAND);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Database not reachable after 30 attempts, aborting.', $process->getErrorOutput());
        $this->assertSame(30, count(array_filter($this->calls(), fn (string $call) => str_starts_with($call, 'php artisan db:monitor'))));
        $this->assertNotContains('php artisan migrate --force', $this->calls());
    }

    public function test_a_stop_signal_during_the_wait_ends_the_bootstrap_at_once(): void
    {
        // Without the trap, a POSIX shell handles the signal only once the
        // step in course ends: the engine's grace period would run out
        // first, and the stop turn into a kill.
        $this->plan(['WAIT_FOR_DATABASE' => 'pgsql', 'PREPARE_DATABASE' => '', 'RUN_MIGRATIONS' => '1', 'SUPERVISE' => '0']);
        $process = $this->entrypoint(self::WEB_COMMAND);
        $process->start();
        $this->waitUntil($process, 'php artisan db:monitor');

        $started = microtime(true);
        $process->signal(SIGTERM);
        $exitCode = $process->wait();
        $elapsed = microtime(true) - $started;

        $this->assertSame(143, $exitCode, $process->getErrorOutput());
        $this->assertLessThan(3, $elapsed, 'The bootstrap must end at the signal, not at the end of the step in course.');
        $this->assertNotContains('php artisan migrate --force', $this->calls());
    }

    public function test_a_failing_boot_plan_stops_the_container(): void
    {
        $this->plan(['WAIT_FOR_DATABASE' => '', 'PREPARE_DATABASE' => '', 'RUN_MIGRATIONS' => '1', 'SUPERVISE' => '1'], planExit: 1);

        $process = $this->runEntrypoint(self::WEB_COMMAND);

        $this->assertSame(1, $process->getExitCode());
        $this->assertSame(['preflight', 'php artisan taskr:boot-plan -- php artisan octane:frankenphp --host=0.0.0.0 --port=8080'], $this->calls());
    }

    public function test_a_failing_step_stops_the_container_before_the_next_one(): void
    {
        $this->plan(['WAIT_FOR_DATABASE' => '', 'PREPARE_DATABASE' => '', 'RUN_MIGRATIONS' => '0', 'SUPERVISE' => '1'], phpExit: 1);

        $process = $this->runEntrypoint(self::WEB_COMMAND);

        $this->assertSame(1, $process->getExitCode());
        $this->assertContains('php artisan config:cache', $this->calls());
        $this->assertNotContains('php artisan route:cache', $this->calls());
        $this->assertNotContains('php artisan taskr:supervise', $this->calls());
    }

    /**
     * @return list<string>
     */
    private static function caches(): array
    {
        return array_map(fn (string $cache) => "php artisan {$cache}", self::CACHES);
    }

    /**
     * The lines docker/entrypoint.sh reads, the way taskr:boot-plan prints
     * them.
     *
     * @param  array<string, string>  $lines
     */
    private function plan(array $lines, int $planExit = 0, int $phpExit = 0, ?int $databaseOkAtAttempt = null): void
    {
        $plan = '';

        foreach ($lines as $key => $value) {
            $plan .= "{$key}={$value}\n";
        }

        file_put_contents($this->root.'/plan.txt', $plan);

        $this->planExit = $planExit;
        $this->phpExit = $phpExit;
        $this->databaseOkAtAttempt = $databaseOkAtAttempt ?? PHP_INT_MAX;
    }

    private int $planExit = 0;

    private int $phpExit = 0;

    private int $databaseOkAtAttempt = PHP_INT_MAX;

    /**
     * @param  list<string>  $command
     */
    private function entrypoint(array $command): Process
    {
        // macOS ships bash as /bin/sh, dash when it is installed: run what
        // the image runs whenever possible.
        $shell = (new ExecutableFinder)->find('dash', '/bin/sh');

        return new Process(
            [$shell, $this->root.'/entrypoint.sh', ...$command],
            $this->root,
            [
                'PATH' => $this->root.'/bin:'.getenv('PATH'),
                'TASKR_TEST_APP' => $this->appDirectory,
                'TASKR_TEST_ROOT' => $this->root,
                'TASKR_TEST_PREFLIGHT' => $this->root.'/preflight.sh',
                'TASKR_TEST_LOG' => $this->log,
                'TASKR_TEST_PLAN' => $this->root.'/plan.txt',
                'TASKR_TEST_PLAN_EXIT' => (string) $this->planExit,
                'TASKR_TEST_PHP_EXIT' => (string) $this->phpExit,
                'TASKR_TEST_DB_MONITOR_ATTEMPTS' => $this->root.'/attempts',
                'TASKR_TEST_DB_MONITOR_OK_AT' => (string) $this->databaseOkAtAttempt,
            ],
            null,
            30,
        );
    }

    /**
     * @param  list<string>  $command
     */
    private function runEntrypoint(array $command): Process
    {
        $process = $this->entrypoint($command);
        $process->run();

        return $process;
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        $log = $this->callsText();

        return $log === '' ? [] : explode("\n", rtrim($log, "\n"));
    }

    private function waitUntil(Process $process, string $needle): void
    {
        $deadline = microtime(true) + 10;

        while ($process->isRunning() && ! str_contains($this->callsText(), $needle)) {
            $this->assertLessThan($deadline, microtime(true), "The entrypoint never reached: {$needle}");
            usleep(20000);
        }

        $this->assertStringContainsString($needle, $this->callsText());
    }

    private function callsText(): string
    {
        return is_file($this->log) ? (string) file_get_contents($this->log) : '';
    }
}
