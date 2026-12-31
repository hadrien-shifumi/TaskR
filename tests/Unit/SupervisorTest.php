<?php

use App\Support\Supervisor\ChildProcess;
use App\Support\Supervisor\Clock;
use App\Support\Supervisor\PidFiles;
use App\Support\Supervisor\ProcessLauncher;
use App\Support\Supervisor\RestartPolicy;
use App\Support\Supervisor\Role;
use App\Support\Supervisor\Supervisor;
use App\Support\Supervisor\SupervisorLog;

class SupervisorFakeChild implements ChildProcess
{
    public bool $closed = false;

    /** @var list<string> */
    public array $stdoutLines = [];

    /** @var list<string> */
    public array $stderrLines = [];

    public function __construct(public readonly int $pid, public readonly string $role, public bool $obeysSignals = true) {}

    public function pid(): int
    {
        return $this->pid;
    }

    public function signal(int $signal): void
    {
        // A child that obeys SIGTERM ends on its own; one that ignores it
        // has to be killed.
        if ($signal === SIGKILL) {
            SupervisorFakeLauncher::current()->scheduleExit($this->pid, 137, 0.1);

            return;
        }

        if ($signal === SIGTERM && $this->obeysSignals) {
            SupervisorFakeLauncher::current()->scheduleExit($this->pid, 0, 0.2);
        }
    }

    /** @return list<array{stream: string, line: string}> */
    public function drainOutput(): array
    {
        $lines = [];

        while (($line = array_shift($this->stdoutLines)) !== null) {
            $lines[] = ['stream' => 'stdout', 'line' => $line];
        }

        while (($line = array_shift($this->stderrLines)) !== null) {
            $lines[] = ['stream' => 'stderr', 'line' => $line];
        }

        return $lines;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

class SupervisorFakeLauncher implements ProcessLauncher
{
    public static self $current;

    /** @var array<int, SupervisorFakeChild> */
    public array $children = [];

    /** @var list<array{command: list<string>, environment: array<string, string>}> */
    public array $starts = [];

    /** @var list<array{pid: int, exitCode: int}> */
    private array $pendingExits = [];

    private int $nextPid = 100;

    /** @var list<array{at: float, pid: int, exitCode: int}> */
    private array $scheduledExits = [];

    public function __construct(private readonly SupervisorFakeClock $clock)
    {
        self::$current = $this;
    }

    public static function current(): self
    {
        return self::$current;
    }

    /** @var list<string> */
    public array $deafRoles = [];

    public function start(array $command, array $environment): ChildProcess
    {
        $role = $command[0] === 'web' ? 'web' : ($command[0] === 'queue' ? 'queue' : 'scheduler');
        $child = new SupervisorFakeChild($this->nextPid++, $role, obeysSignals: ! in_array($role, $this->deafRoles, true));
        $this->children[$child->pid] = $child;
        $this->starts[] = ['command' => $command, 'environment' => $environment];

        return $child;
    }

    public function reap(): ?array
    {
        foreach ($this->scheduledExits as $index => $exit) {
            if ($exit['at'] <= $this->clock->now()) {
                unset($this->scheduledExits[$index]);

                return ['pid' => $exit['pid'], 'exitCode' => $exit['exitCode']];
            }
        }

        return array_shift($this->pendingExits);
    }

    /**
     * The child ends at the given virtual time.
     */
    public function scheduleExit(int $pid, int $exitCode, float $delay): void
    {
        $this->scheduledExits[] = ['at' => $this->clock->now() + $delay, 'pid' => $pid, 'exitCode' => $exitCode];
    }

    public function child(string $role, int $occurrence = 0): SupervisorFakeChild
    {
        $children = array_values(array_filter($this->children, fn (SupervisorFakeChild $child) => $child->role === $role));

        return $children[$occurrence];
    }

    /**
     * The process currently running the role (the latest one started).
     */
    public function latestChild(string $role): SupervisorFakeChild
    {
        $children = array_values(array_filter($this->children, fn (SupervisorFakeChild $child) => $child->role === $role));

        return $children[array_key_last($children)];
    }
}

class SupervisorFakeClock implements Clock
{
    private float $now = 0.0;

    /** @var list<array{at: float, callback: callable(): void}> */
    private array $events = [];

    public function __construct(private readonly float $deadline = 120.0)
    {
        // The deadline guards the tests against a loop that never ends.
    }

    public function now(): float
    {
        return $this->now;
    }

    public function sleep(float $seconds): void
    {
        $this->now += $seconds;

        if ($this->now > $this->deadline) {
            throw new RuntimeException('The supervisor loop did not end before the virtual deadline.');
        }

        foreach ($this->events as $index => $event) {
            if ($event['at'] <= $this->now) {
                unset($this->events[$index]);
                ($event['callback'])();
            }
        }
    }

    public function at(float $time, callable $callback): void
    {
        $this->events[] = ['at' => $time, 'callback' => $callback];
    }
}

class SupervisorRecordingLog implements SupervisorLog
{
    /** @var list<string> */
    public array $lines = [];

    public function write(string $line, bool $error = false): void
    {
        $this->lines[] = ($error ? 'ERR ' : 'OUT ').$line;
    }

    public function joined(): string
    {
        return implode("\n", $this->lines);
    }
}

/**
 * @param  list<Role>  $roles
 * @return array{Supervisor, SupervisorFakeLauncher, SupervisorFakeClock, SupervisorRecordingLog, PidFiles}
 */
function supervisorHarness(array $roles = [], float $stopTimeout = 8.0, float $deadline = 120.0): array
{
    $clock = new SupervisorFakeClock($deadline);
    $launcher = new SupervisorFakeLauncher($clock);
    $log = new SupervisorRecordingLog;
    $pids = new PidFiles(sys_get_temp_dir().'/taskr-supervisor-test-'.bin2hex(random_bytes(4)));

    $roles = $roles ?: [
        new Role('web', ['web'], fatal: true, marker: 'octane'),
        new Role('queue', ['queue', '--tries=3'], environment: ['MERCURE_URL' => 'http://hub'], marker: 'queue:work'),
        new Role('scheduler', ['scheduler'], marker: 'schedule:work'),
    ];

    return [new Supervisor($roles, $launcher, $clock, new RestartPolicy, $log, $pids, $stopTimeout), $launcher, $clock, $log, $pids];
}

describe('restart policy', function () {
    test('a crashing child is restarted with an exponential backoff capped at thirty seconds', function () {
        $policy = new RestartPolicy;

        expect(array_map(fn (int $failures) => $policy->delay($failures), range(1, 8)))->toBe([1.0, 2.0, 4.0, 8.0, 16.0, 30.0, 30.0, 30.0]);
    });

    test('a child that ran long enough is restarted after the base delay', function () {
        $policy = new RestartPolicy;

        expect($policy->isStable(31.0))->toBeTrue()->and($policy->isStable(29.0))->toBeFalse();
    });
});

describe('supervisor', function () {
    test('every role is started with its environment and recorded in its pid file', function () {
        [$supervisor, $launcher, $clock, $log, $pids] = supervisorHarness();
        $clock->at(1.0, fn () => $supervisor->requestStop('SIGTERM'));

        expect($supervisor->run())->toBe(0);

        expect(array_map(fn (array $start) => $start['command'], $launcher->starts))->toBe([['web'], ['queue', '--tries=3'], ['scheduler']])
            ->and($launcher->starts[1]['environment'])->toBe(['MERCURE_URL' => 'http://hub'])
            ->and($launcher->starts[0]['environment'])->toBe([])
            ->and($log->joined())->toContain('[taskr:supervise] web started (pid '.$launcher->child('web')->pid.')')
            ->and($log->joined())->toContain('[taskr:supervise] queue started (pid '.$launcher->child('queue')->pid.')')
            ->and($log->joined())->toContain('[taskr:supervise] scheduler started (pid '.$launcher->child('scheduler')->pid.')');

        foreach (['web', 'queue', 'scheduler'] as $role) {
            expect($pids->read($role))->toBeNull();
        }
    });

    test('a dead worker is restarted after the policy delay and its pid file follows', function () {
        [$supervisor, $launcher, $clock, $log, $pids] = supervisorHarness();
        $queue = fn () => $launcher->child('queue');
        $clock->at(3.0, fn () => $launcher->scheduleExit($queue()->pid, 1, 0.0));
        $clock->at(6.0, fn () => $supervisor->requestStop('SIGTERM'));

        expect($supervisor->run())->toBe(0);

        $restarted = $launcher->child('queue', 1);

        expect($restarted)->not->toBeNull()
            ->and($restarted->pid)->not->toBe($queue()->pid)
            ->and($log->joined())->toContain('[taskr:supervise] queue exited with code 1, restarting in 1 s')
            // The exit is seen within one tick, the restart one policy delay later.
            ->and($log->joined())->toContain('[taskr:supervise] queue started (pid '.$restarted->pid.')')
            ->and($queue()->closed)->toBeTrue();
    });

    test('repeated crashes back off exponentially and reset after a stable run', function () {
        [$supervisor, $launcher, $clock, $log] = supervisorHarness();
        $exit = function (float $at) use ($launcher, $clock): void {
            $clock->at($at, function () use ($launcher): void {
                $launcher->scheduleExit($launcher->latestChild('scheduler')->pid, 2, 0.0);
            });
        };
        // Crash at 1 s (up 1 s), again at 3 s (up 1 s after a 1 s restart),
        // then a 77 s stable run: the counter resets, back to 1 s.
        $exit(1.0);
        $exit(3.0);
        $exit(80.0);
        $clock->at(90.0, fn () => $supervisor->requestStop('SIGTERM'));

        expect($supervisor->run())->toBe(0);

        expect($log->joined())->toContain('scheduler exited with code 2, restarting in 1 s')
            ->and(substr_count($log->joined(), 'scheduler exited with code 2, restarting in 1 s'))->toBe(2)
            ->and($log->joined())->toContain('scheduler exited with code 2, restarting in 2 s')
            ->and(substr_count($log->joined(), 'scheduler exited with code 2, restarting in 2 s'))->toBe(1)
            ->and($log->joined())->not->toContain('restarting in 4 s');
    });

    test('a dead web role stops every role and exits with an error code', function () {
        [$supervisor, $launcher, $clock, $log] = supervisorHarness();
        $clock->at(2.0, fn () => $launcher->scheduleExit($launcher->child('web')->pid, 0, 0.0));

        expect($supervisor->run())->toBe(1);

        expect($log->joined())->toContain('ERR [taskr:supervise] web exited with code 0: the web role is fatal, stopping the container')
            ->and($log->joined())->toContain('[taskr:supervise] queue exited with code 0')
            ->and($log->joined())->not->toContain('restarting')
            ->and(count($launcher->starts))->toBe(3);
    });

    test('the web exit code is propagated when it is not zero', function () {
        [$supervisor, $launcher, $clock] = supervisorHarness();
        $clock->at(2.0, fn () => $launcher->scheduleExit($launcher->child('web')->pid, 7, 0.0));

        expect($supervisor->run())->toBe(7);
    });

    test('a stop request terminates every role and exits cleanly', function () {
        [$supervisor, $launcher, $clock, $log, $pids] = supervisorHarness();
        foreach (['web', 'queue', 'scheduler'] as $role) {
            expect($pids->read($role))->toBeNull();
        }
        $clock->at(5.0, function () use ($supervisor, $pids): void {
            // Running: every pid file is in place when the stop arrives.
            foreach (['web', 'queue', 'scheduler'] as $role) {
                expect($pids->read($role))->toBeInt();
            }

            $supervisor->requestStop('SIGTERM');
        });

        expect($supervisor->run())->toBe(0);

        expect($log->joined())->toContain('[taskr:supervise] stop requested (SIGTERM): stopping web, queue, scheduler')
            ->and($log->joined())->not->toContain('killing');
        foreach (['web', 'queue', 'scheduler'] as $launcherRole) {
            expect($pids->read($launcherRole))->toBeNull();
        }
    });

    test('a role that ignores the stop signal is killed after the stop timeout', function () {
        [$supervisor, $launcher, $clock, $log] = supervisorHarness(stopTimeout: 4.0);
        // A queue worker stuck in a job ignores SIGTERM: it must be killed.
        $launcher->deafRoles = ['queue'];
        $clock->at(1.0, fn () => $supervisor->requestStop('SIGINT'));

        expect($supervisor->run())->toBe(0);

        expect($log->joined())->toContain('ERR [taskr:supervise] queue did not stop within 4 s after SIGTERM, killing it')
            ->and($log->joined())->toContain('[taskr:supervise] stop requested (SIGINT)')
            ->and($log->joined())->not->toContain('web did not stop');
    });

    test('children output is prefixed with their role and keeps its stream', function () {
        [$supervisor, $launcher, $clock, $log] = supervisorHarness();
        $clock->at(0.5, function () use ($launcher): void {
            $launcher->child('queue')->stdoutLines[] = 'INFO  Processing jobs from the [default] queue.';
            $launcher->child('scheduler')->stderrLines[] = 'scheduled task failed';
        });
        $clock->at(2.0, fn () => $supervisor->requestStop('SIGTERM'));

        expect($supervisor->run())->toBe(0);

        expect($log->lines)->toContain('OUT [queue] INFO  Processing jobs from the [default] queue.')
            ->and($log->lines)->toContain('ERR [scheduler] scheduled task failed');
    });

    test('an orphan process is reaped without being mistaken for a role', function () {
        [$supervisor, $launcher, $clock, $log] = supervisorHarness();
        $clock->at(1.0, function () use ($launcher): void {
            // A grandchild reparented to the supervisor (a schedule:run
            // execution) ends: no role is restarted because of it.
            $launcher->scheduleExit(999, 0, 0.0);
        });
        $clock->at(3.0, fn () => $supervisor->requestStop('SIGTERM'));

        expect($supervisor->run())->toBe(0)
            ->and(count($launcher->starts))->toBe(3)
            ->and($log->joined())->not->toContain('restarting');
    });

    test('a role waiting for its restart is not restarted when the stop arrives', function () {
        [$supervisor, $launcher, $clock] = supervisorHarness(deadline: 10.0);
        $clock->at(1.0, fn () => $launcher->scheduleExit($launcher->child('queue')->pid, 1, 0.0));
        $clock->at(1.4, fn () => $supervisor->requestStop('SIGTERM'));

        expect($supervisor->run())->toBe(0)
            ->and(count($launcher->starts))->toBe(3);
    });
});
