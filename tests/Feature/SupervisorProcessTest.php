<?php

namespace Tests\Feature;

use App\Support\Supervisor\ChildProcess;
use App\Support\Supervisor\PidFiles;
use App\Support\Supervisor\ProcOpenLauncher;
use App\Support\Supervisor\RestartPolicy;
use App\Support\Supervisor\Role;
use App\Support\Supervisor\Supervisor;
use App\Support\Supervisor\SupervisorLog;
use App\Support\Supervisor\SystemClock;
use Tests\TestCase;

/**
 * The real adapters over proc_open, pcntl and usleep, with real processes:
 * what the unit tests fake is proven here against the operating system.
 * Needs pcntl (the image ships it; so does a dev PHP).
 */
class SupervisorProcessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('pcntl is required to supervise processes.');
        }
    }

    public function test_the_launcher_runs_a_command_with_its_environment_and_reports_its_exit(): void
    {
        $launcher = new ProcOpenLauncher;
        $child = $launcher->start(['sh', '-c', 'echo "url=$TASKR_TEST_URL"; printf "partial "; sleep 0.2; echo "line"; echo "to stderr" >&2; exit 3'], ['TASKR_TEST_URL' => 'http://hub']);
        $lines = [];
        $exited = null;

        while ($exited === null) {
            foreach ($child->drainOutput() as $line) {
                $lines[] = $line;
            }

            $exited = $launcher->reap();
            usleep(20000);
        }

        // Output written after the exit is caught by the last drain.
        foreach ($child->drainOutput() as $line) {
            $lines[] = $line;
        }

        $child->close();

        $this->assertSame(['pid' => $child->pid(), 'exitCode' => 3], $exited);
        $this->assertSame([
            ['stream' => 'stdout', 'line' => 'url=http://hub'],
            ['stream' => 'stdout', 'line' => 'partial line'],
            ['stream' => 'stderr', 'line' => 'to stderr'],
        ], $lines);
    }

    public function test_a_real_supervisor_restarts_a_crashing_child_and_ends_when_the_web_dies(): void
    {
        $log = new class implements SupervisorLog
        {
            /** @var list<string> */
            public array $lines = [];

            public function write(string $line, bool $error = false): void
            {
                $this->lines[] = ($error ? 'ERR ' : 'OUT ').$line;
            }
        };

        $supervisor = new Supervisor(
            [
                new Role('web', ['sh', '-c', 'sleep 3; exit 0'], fatal: true, marker: 'octane'),
                new Role('queue', ['sh', '-c', 'echo "worker up"; exit 0'], marker: 'queue:work'),
            ],
            new ProcOpenLauncher,
            new SystemClock,
            new RestartPolicy,
            $log,
            new PidFiles(sys_get_temp_dir().'/taskr-supervisor-real-'.bin2hex(random_bytes(4))),
            3.0,
        );

        $started = microtime(true);
        $exitCode = $supervisor->run();

        $this->assertSame(1, $exitCode);
        $this->assertLessThan(6, microtime(true) - $started);
        $joined = implode("\n", $log->lines);

        $this->assertStringContainsString('[taskr:supervise] web exited with code 0: the web role is fatal, stopping the container', $joined);
        // Two deaths in a row, under a second apart: 1 s, then 2 s.
        $this->assertStringContainsString('[queue] worker up', $joined);
        $this->assertStringContainsString('queue exited with code 0, restarting in 1 s', $joined);
        $this->assertStringContainsString('queue exited with code 0, restarting in 2 s', $joined);
        $this->assertStringNotContainsString('reaped orphan', $joined);
    }

    public function test_a_sigterm_to_the_supervisor_stops_every_child_and_returns_zero(): void
    {
        $log = new class implements SupervisorLog
        {
            /** @var list<string> */
            public array $lines = [];

            public function write(string $line, bool $error = false): void
            {
                $this->lines[] = $line;
            }
        };

        $supervisor = new Supervisor(
            [
                new Role('web', ['sh', '-c', 'sleep 30'], fatal: true, marker: 'octane'),
                // The child asks its parent (the supervisor) to stop, the
                // way docker stop does.
                new Role('queue', ['sh', '-c', 'sleep 0.5; kill -TERM "$PPID"; sleep 30'], marker: 'queue:work'),
            ],
            new ProcOpenLauncher,
            new SystemClock,
            new RestartPolicy,
            $log,
            new PidFiles(sys_get_temp_dir().'/taskr-supervisor-real-'.bin2hex(random_bytes(4))),
            3.0,
        );

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $supervisor->requestStop('SIGTERM'));

        try {
            $started = microtime(true);
            $exitCode = $supervisor->run();
        } finally {
            pcntl_signal(SIGTERM, SIG_DFL);
        }

        $this->assertSame(0, $exitCode);
        $this->assertLessThan(5, microtime(true) - $started);
        $this->assertContains('[taskr:supervise] stop requested (SIGTERM): stopping web, queue', $log->lines);
        $this->assertContains('[taskr:supervise] web exited with code 143', $log->lines);
    }

    public function test_a_child_ignoring_sigterm_is_killed_after_the_stop_timeout(): void
    {
        $supervisor = new Supervisor(
            [
                new Role('web', ['sh', '-c', 'sleep 30; exit 0'], fatal: true, marker: 'octane'),
                new Role('queue', ['sh', '-c', 'trap "" TERM; sleep 0.5; kill -TERM "$PPID"; sleep 30'], marker: 'queue:work'),
            ],
            new ProcOpenLauncher,
            new SystemClock,
            new RestartPolicy,
            $log = new class implements SupervisorLog
            {
                /** @var list<string> */
                public array $lines = [];

                public function write(string $line, bool $error = false): void
                {
                    $this->lines[] = ($error ? 'ERR ' : 'OUT ').$line;
                }
            },
            new PidFiles(sys_get_temp_dir().'/taskr-supervisor-real-'.bin2hex(random_bytes(4))),
            1.0,
        );

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $supervisor->requestStop('SIGTERM'));

        try {
            $exitCode = $supervisor->run();
        } finally {
            pcntl_signal(SIGTERM, SIG_DFL);
        }

        $this->assertSame(0, $exitCode);
        $this->assertContains('ERR [taskr:supervise] queue did not stop within 1 s after SIGTERM, killing it', $log->lines);
        // The forced end is reported like any other exit (stdout, not an error line).
        $this->assertContains('OUT [taskr:supervise] queue exited with code 137', $log->lines);
    }

    public function test_the_child_environment_is_the_supervisor_s_plus_the_role_overrides(): void
    {
        $launcher = new ProcOpenLauncher;
        $child = $launcher->start(['sh', '-c', 'echo "$PATH" | grep -q . && echo "path-ok"; echo "override=$TASKR_TEST_OVERRIDE"'], ['TASKR_TEST_OVERRIDE' => 'yes']);
        $output = $this->runToEnd($launcher, $child);

        $this->assertSame(['path-ok', 'override=yes'], $output);
    }

    /**
     * @return list<string>
     */
    private function runToEnd(ProcOpenLauncher $launcher, ChildProcess $child): array
    {
        $lines = [];
        $exited = null;

        while ($exited === null) {
            foreach ($child->drainOutput() as $line) {
                $lines[] = $line['line'];
            }

            $exited = $launcher->reap();
            usleep(20000);
        }

        foreach ($child->drainOutput() as $line) {
            $lines[] = $line['line'];
        }

        $child->close();

        return $lines;
    }
}
