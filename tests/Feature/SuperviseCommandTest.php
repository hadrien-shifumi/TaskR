<?php

namespace Tests\Feature;

use App\Support\Supervisor\HttpWebProbe;
use App\Support\Supervisor\SystemProcessProbe;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * taskr:supervise and taskr:health against the operating system, the way
 * the container runs them: real children, a real HTTP answer, a real stop
 * signal. Needs pcntl and posix (the image ships both; so does a dev PHP).
 */
class SuperviseCommandTest extends TestCase
{
    private const array ROLES = ['web' => 'octane', 'queue' => 'queue:work', 'scheduler' => 'schedule:work'];

    /** @var list<Process> */
    private array $servers = [];

    /** @var array<int, resource> */
    private array $spawned = [];

    private string $runDirectory;

    private int $webPort;

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_waitpid') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl and posix are required to supervise processes.');
        }

        $this->runDirectory = storage_path('framework/supervisor');
        File::deleteDirectory($this->runDirectory);
        $this->webPort = $this->freePort();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop(0);
        }

        foreach ($this->spawned as $pid => $process) {
            if (posix_kill($pid, 0)) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }

            proc_close($process);
        }

        File::deleteDirectory($this->runDirectory);

        parent::tearDown();
    }

    public function test_the_command_refuses_outside_the_single_container_mode(): void
    {
        $run = $this->artisanRun(['taskr:supervise', '--', ...$this->webCommand()], ['DB_CONNECTION' => 'pgsql']);

        $this->assertSame(1, $run->run(), $run->output());
        $this->assertStringContainsString('taskr:supervise', $run->output());
        $this->assertDirectoryDoesNotExist($this->runDirectory);
    }

    public function test_the_command_runs_the_three_roles_until_a_stop_and_leaves_no_pid_file(): void
    {
        $this->startWebServer();
        $process = $this->supervisor();
        $this->waitUntil($process, 'scheduler started');

        $pids = [];

        foreach (array_keys(self::ROLES) as $role) {
            $pid = (int) file_get_contents($this->runDirectory."/{$role}.pid");
            $this->assertTrue(posix_kill($pid, 0), "The {$role} role is running.");
            $pids[$role] = $pid;
        }

        $this->assertFileExists($this->runDirectory.'/state.json');

        $health = $this->artisanRun(['taskr:health']);

        $this->assertSame(0, $health->run(), $health->output());
        $this->assertSame("web running\nqueue running\nscheduler running\nweb answering\n", $health->output());

        $started = microtime(true);
        $process->signal(SIGTERM);
        $process->wait();
        $elapsed = microtime(true) - $started;

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertLessThan(5, $elapsed, 'The stop ends well inside the engine\'s grace period.');

        foreach ($pids as $role => $pid) {
            $this->assertFileDoesNotExist($this->runDirectory."/{$role}.pid");
            $this->assertFalse(posix_kill($pid, 0), "The {$role} role is gone.");
        }

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertStringContainsString('[taskr:supervise] stop requested (SIGTERM): stopping web, queue, scheduler', $output);
        $this->assertStringContainsString('[taskr:supervise] web exited with code 143', $output);
        $this->assertStringContainsString('[taskr:supervise] queue exited', $output);
        $this->assertStringContainsString('[taskr:supervise] scheduler exited', $output);
    }

    public function test_a_stale_pid_file_from_a_previous_run_does_not_survive_the_start(): void
    {
        // A hard kill leaves the previous run's files on the storage
        // volume: the new run must not be judged on them.
        File::ensureDirectoryExists($this->runDirectory);
        file_put_contents($this->runDirectory.'/queue.pid', "999999\n");

        $process = $this->supervisor();

        try {
            $this->waitUntil($process, 'scheduler started');

            $this->assertNotSame('999999', trim((string) file_get_contents($this->runDirectory.'/queue.pid')));
        } finally {
            $process->signal(SIGTERM);
            $process->wait();
        }
    }

    public function test_the_web_death_ends_the_container_with_the_web_exit_code(): void
    {
        $process = $this->supervisor([PHP_BINARY, '-r', 'exit(3);', '--', 'octane']);
        $exitCode = $process->wait();
        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(3, $exitCode, $output);
        $this->assertStringContainsString('[taskr:supervise] web exited with code 3: the web role is fatal, stopping the container', $output);
        $this->assertStringContainsString('[taskr:supervise] queue exited', $output);
        $this->assertStringContainsString('[taskr:supervise] scheduler exited', $output);
    }

    public function test_health_is_one_when_a_role_is_dead(): void
    {
        $this->startWebServer();
        $queue = $this->spawn('queue:work');
        $this->writeState(['web' => $this->spawn('octane'), 'queue' => $queue, 'scheduler' => $this->spawn('schedule:work')]);

        posix_kill($queue, SIGKILL);
        pcntl_waitpid($queue, $status);

        $health = $this->artisanRun(['taskr:health']);

        $this->assertSame(1, $health->run(), $health->output());
        $this->assertStringContainsString("queue not running (pid {$queue} ended)", $health->output());
        $this->assertStringContainsString('web answering', $health->output());
    }

    public function test_health_is_one_when_a_pid_file_is_corrupted(): void
    {
        $this->startWebServer();
        $this->writeState(['web' => $this->spawn('octane'), 'queue' => 'nobody', 'scheduler' => $this->spawn('schedule:work')]);

        $health = $this->artisanRun(['taskr:health']);

        $this->assertSame(1, $health->run(), $health->output());
        $this->assertStringContainsString('queue not running (pid file unreadable)', $health->output());
    }

    public function test_health_is_one_without_a_running_supervisor(): void
    {
        // The split deployment (PostgreSQL): nothing supervises here.
        $health = $this->artisanRun(['taskr:health']);

        $this->assertSame(1, $health->run(), $health->output());
        $this->assertStringContainsString('taskr:supervise is not running', $health->output());
    }

    public function test_the_process_probe_checks_the_command_line_of_the_pid(): void
    {
        $probe = new SystemProcessProbe;
        $worker = $this->spawn('queue:work');

        $this->assertTrue($probe->exists($worker));
        $this->assertStringContainsString('queue:work', (string) $probe->commandLine($worker));
        // A pid alone does not make a role: the command line does.
        $this->assertStringNotContainsString('octane', (string) $probe->commandLine($worker));
        $this->assertNull($probe->commandLine(999999));

        posix_kill($worker, SIGKILL);
        pcntl_waitpid($worker, $status);

        $this->assertFalse($probe->exists($worker));
    }

    public function test_the_web_probe_answers_for_a_real_server(): void
    {
        $url = $this->startWebServer();
        $probe = new HttpWebProbe;

        $this->assertTrue($probe->responds($url.'/up'));
        $this->assertFalse($probe->responds($url.'/down'), 'A server that answers with an error is not a healthy web.');
        $this->assertFalse($probe->responds('http://127.0.0.1:1/up'), 'Nothing listens there.');
    }

    /**
     * The container command, playing the web role: it ends at the stop
     * signal like a process does, and listens on the test's own port. A
     * plain PHP process rather than a shell: the shell would exec its
     * single command and drop the marker from its command line.
     *
     * @return list<string>
     */
    private function webCommand(): array
    {
        return [PHP_BINARY, '-r', 'sleep(60);', '--', 'octane', '--host=127.0.0.1', "--port={$this->webPort}"];
    }

    /**
     * @param  list<string>|null  $command
     */
    private function supervisor(?array $command = null): Process
    {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'taskr:supervise', '--', ...$command ?? $this->webCommand()],
            base_path(),
            ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => storage_path('framework/testing/supervise.sqlite')] + array_map('strval', getenv()),
            null,
            60,
        );
        $process->start();

        return $process;
    }

    private function waitUntil(Process $process, string $needle): void
    {
        $output = '';
        $process->waitUntil(function (string $type, string $chunk) use (&$output, $needle): bool {
            $output .= $chunk;

            return str_contains($output, $needle);
        });

        $this->assertStringContainsString($needle, $output.$process->getOutput().$process->getErrorOutput());
    }

    /**
     * @param  list<string>  $command
     */
    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    private function artisanRun(array $command, array $environment = []): ArtisanRun
    {
        return new ArtisanRun([PHP_BINARY, 'artisan', ...$command], base_path(), $environment + array_map('strval', getenv()));
    }

    /**
     * A real process whose command line carries the role's marker.
     */
    private function spawn(string $marker): int
    {
        $process = proc_open([PHP_BINARY, '-r', 'sleep(60);', '--', $marker], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        $this->assertIsResource($process);

        // proc_close() waits for the process: the handle is kept until tearDown ends it.
        $pid = (int) proc_get_status($process)['pid'];
        $this->spawned[$pid] = $process;

        return $pid;
    }

    /**
     * A PHP built-in server on the test's port, answering 200 everywhere
     * but /down (503). Stopped in tearDown.
     */
    private function startWebServer(): string
    {
        $documentRoot = sys_get_temp_dir().'/taskr-web-probe-'.bin2hex(random_bytes(4));
        mkdir($documentRoot);
        file_put_contents($documentRoot.'/index.php', '<?php http_response_code($_SERVER["REQUEST_URI"] === "/down" ? 503 : 200); echo "ok";');

        $url = "http://127.0.0.1:{$this->webPort}";
        $server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$this->webPort}", '-t', $documentRoot], $documentRoot, null, null, 30);
        $server->start();
        $this->servers[] = $server;

        $probe = new HttpWebProbe;
        $deadline = microtime(true) + 5;

        while (! $probe->responds($url.'/up')) {
            $this->assertLessThan($deadline, microtime(true), 'The test web server never answered.');
            usleep(50000);
        }

        return $url;
    }

    /**
     * @param  array<string, int|string>  $pids
     */
    private function writeState(array $pids): void
    {
        File::ensureDirectoryExists($this->runDirectory);
        file_put_contents($this->runDirectory.'/state.json', json_encode([
            'webUrl' => "http://127.0.0.1:{$this->webPort}/up",
            'roles' => self::ROLES,
        ], JSON_THROW_ON_ERROR));

        foreach ($pids as $role => $pid) {
            file_put_contents($this->runDirectory."/{$role}.pid", $pid."\n");
        }
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $port = parse_url((string) stream_socket_get_name($socket, false))['port'];
        fclose($socket);

        return $port;
    }
}

/**
 * An artisan command run in a process of its own, its output kept for the
 * assertions that follow.
 */
class ArtisanRun
{
    private readonly Process $process;

    private string $output = '';

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public function __construct(array $command, string $directory, array $environment)
    {
        $this->process = new Process($command, $directory, $environment, null, 30);
    }

    public function run(): int
    {
        $this->process->run();
        $this->output = $this->process->getOutput().$this->process->getErrorOutput();

        return $this->process->getExitCode();
    }

    public function output(): string
    {
        return $this->output;
    }
}
