<?php

namespace Tests\Feature;

use App\Support\BootPlan;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\Concerns\InteractsWithEnvironmentVariables;
use Tests\TestCase;

/**
 * The lines docker/entrypoint.sh reads to execute the boot decisions: one
 * KEY=value per decision, nothing else on stdout, so the shell can parse
 * them with `read` and no eval.
 */
class BootPlanCommandTest extends TestCase
{
    use InteractsWithEnvironmentVariables;

    private const array WEB_COMMAND = ['php', 'artisan', 'octane:frankenphp', '--host=0.0.0.0', '--port=8080'];

    /**
     * @param  array<string, string|null>  $environment
     * @param  list<string>  $command
     * @return array<string, string>
     */
    private function bootPlan(array $environment, array $command = self::WEB_COMMAND): array
    {
        $output = new BufferedOutput;
        $exitCode = null;

        $this->withEnvironmentVariables($environment, function () use ($command, $output, &$exitCode): void {
            $exitCode = Artisan::call('taskr:boot-plan', ['container-command' => $command], $output);
        });

        $this->assertSame(0, $exitCode);

        return $this->parseLines($output->fetch());
    }

    public function test_the_postgresql_boot_plan_keeps_the_split_deployment_decisions(): void
    {
        $this->assertSame([
            'WAIT_FOR_DATABASE' => 'pgsql',
            'PREPARE_DATABASE' => '',
            'RUN_MIGRATIONS' => '0',
            'SUPERVISE' => '0',
        ], $this->bootPlan(['DB_CONNECTION' => 'pgsql']));
    }

    public function test_the_sqlite_boot_plan_prepares_the_file_migrates_and_supervises(): void
    {
        $database = sys_get_temp_dir().'/taskr-boot-plan-'.bin2hex(random_bytes(4)).'/database.sqlite';

        $this->assertSame([
            'WAIT_FOR_DATABASE' => '',
            'PREPARE_DATABASE' => $database,
            'RUN_MIGRATIONS' => '1',
            'SUPERVISE' => '1',
            // Defaults for the whole container: the entrypoint caches the
            // configuration right after this, for every process of it.
            'EXPORT_MERCURE_URL' => 'http://127.0.0.1:8080/.well-known/mercure',
            'EXPORT_MERCURE_PUBLIC_URL' => 'http://localhost:8080/.well-known/mercure',
            'EXPORT_MERCURE_COOKIE_NAME' => 'mercure_access_token',
        ], $this->bootPlan([
            'DB_CONNECTION' => '',
            'DB_DATABASE' => $database,
            'BROADCAST_CONNECTION' => 'mercure',
            'APP_URL' => 'http://localhost:8080',
            'MERCURE_URL' => '',
            'MERCURE_PUBLIC_URL' => '',
            'MERCURE_COOKIE_NAME' => '',
        ]));
    }

    public function test_the_worker_timeout_stays_below_the_shipped_retry_after(): void
    {
        // The queue hands a job over again retry_after seconds after it was
        // taken: the worker must have given up on it before, or two workers
        // run the same job at once.
        $plan = BootPlan::resolve([], self::WEB_COMMAND, base_path());
        $queue = collect($plan->roles)->firstWhere('name', 'queue');
        $timeout = collect($queue->command)->first(fn (string $argument) => str_starts_with($argument, '--timeout='));

        $this->assertNotNull($timeout, 'The queue worker command carries no --timeout option.');
        $this->assertLessThan(config('queue.connections.database.retry_after'), (int) substr($timeout, strlen('--timeout=')));
    }

    public function test_the_worker_command_is_not_supervised(): void
    {
        $database = sys_get_temp_dir().'/taskr-worker-'.bin2hex(random_bytes(4)).'.sqlite';

        $this->assertSame([
            'WAIT_FOR_DATABASE' => '',
            'PREPARE_DATABASE' => $database,
            'RUN_MIGRATIONS' => '0',
            'SUPERVISE' => '0',
        ], $this->bootPlan(['DB_CONNECTION' => '', 'DB_DATABASE' => $database], ['php', 'artisan', 'queue:work']));
    }

    public function test_the_container_command_reaches_the_plan_after_the_separator(): void
    {
        // The entrypoint runs `php artisan taskr:boot-plan -- "$@"`: the
        // container command's own options must reach the plan untouched.
        $process = new Process([PHP_BINARY, 'artisan', 'taskr:boot-plan', '--', ...self::WEB_COMMAND], base_path(), [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => sys_get_temp_dir().'/taskr-separator.sqlite',
        ] + array_map('strval', getenv()), null, 30);
        $process->mustRun();

        $this->assertSame('1', $this->parseLines($process->getOutput())['SUPERVISE'] ?? null);
        $this->assertStringNotContainsString('option does not exist', $process->getErrorOutput().$process->getOutput());
    }

    /**
     * @return array<string, string>
     */
    private function parseLines(string $output): array
    {
        $parsed = [];

        foreach (array_filter(explode("\n", $output)) as $line) {
            $this->assertMatchesRegularExpression('/^[A-Z_]+=.*$/', $line, 'Every boot plan line is a KEY=value pair: '.$line);

            [$key, $value] = explode('=', $line, 2);
            $parsed[$key] = $value;
        }

        return $parsed;
    }
}
