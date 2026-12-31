<?php

namespace App\Support\Supervisor;

/**
 * Runs every role of the single-container deployment and owns the
 * container's fate: starts them, restarts the ones that die (with a
 * backoff), stops them all on request, and ends the container with an
 * error when a fatal role — the web server — dies.
 *
 * The loop is one deterministic state machine over three ports (launcher,
 * clock, log): unit tests drive it with fakes and virtual time; the
 * adapters over proc_open, pcntl and usleep are exercised separately.
 */
final class Supervisor
{
    private const float TICK_SECONDS = 0.2;

    /** @var array<string, RoleState> */
    private array $states = [];

    private bool $stopRequested = false;

    private string $stopReason = '';

    private bool $stopping = false;

    private bool $killRequested = false;

    private float $killDeadline = 0.0;

    private int $exitCode = 0;

    /**
     * @param  list<Role>  $roles
     * @param  float  $stopTimeout  Seconds a role gets to stop after SIGTERM before being killed
     */
    public function __construct(
        private readonly array $roles,
        private readonly ProcessLauncher $launcher,
        private readonly Clock $clock,
        private readonly RestartPolicy $policy,
        private readonly SupervisorLog $log,
        private readonly PidFiles $pidFiles,
        private readonly float $stopTimeout,
    ) {}

    /**
     * Ask for a graceful stop. Safe from a signal handler: it only records
     * the request; the loop acts on it at the next tick. The first reason
     * wins.
     */
    public function requestStop(string $reason): void
    {
        $this->stopRequested = true;

        if ($this->stopReason === '') {
            $this->stopReason = $reason;
        }
    }

    /**
     * Blocks until every role stopped. Returns the container's exit code:
     * 0 for a requested stop, the web role's (at least 1) when it died.
     */
    public function run(): int
    {
        foreach ($this->roles as $role) {
            $this->states[$role->name] = new RoleState($role);
        }

        foreach ($this->states as $state) {
            $this->start($state);
        }

        while (true) {
            $this->collectExits();
            $this->collectOutput();

            if ($this->stopRequested && ! $this->stopping) {
                $this->beginShutdown("stop requested ({$this->stopReason})");
            }

            if ($this->stopping) {
                $this->killStragglers();

                if ($this->allStopped()) {
                    return $this->exitCode;
                }
            } else {
                $this->restartDueRoles();
            }

            $this->clock->sleep(self::TICK_SECONDS);
        }
    }

    private function start(RoleState $state): void
    {
        $process = $this->launcher->start($state->role->command, $state->role->environment);

        $state->process = $process;
        $state->startedAt = $this->clock->now();
        $state->restartAt = null;

        $this->pidFiles->write($state->role->name, $process->pid());

        $this->log->write("[taskr:supervise] {$state->role->name} started (pid {$process->pid()})");
    }

    private function collectExits(): void
    {
        while (($exited = $this->launcher->reap()) !== null) {
            $state = $this->stateForPid($exited['pid']);

            if ($state === null) {
                // A grandchild reparented to the supervisor (a schedule:run
                // execution, the FrankenPHP server): reaped, never counted
                // as a role.
                $this->log->write("[taskr:supervise] reaped orphan process {$exited['pid']} (exit code {$exited['exitCode']})");

                continue;
            }

            $this->handleExit($state, $exited['exitCode']);
        }
    }

    private function handleExit(RoleState $state, int $exitCode): void
    {
        $this->collectRoleOutput($state);
        $state->process?->close();
        $state->process = null;
        $this->pidFiles->remove($state->role->name);

        if ($this->stopping) {
            $this->log->write("[taskr:supervise] {$state->role->name} exited with code {$exitCode}");

            return;
        }

        if ($state->role->fatal) {
            $this->log->write("[taskr:supervise] {$state->role->name} exited with code {$exitCode}: the {$state->role->name} role is fatal, stopping the container", error: true);

            $this->exitCode = max($exitCode, 1);
            $this->beginShutdown("{$state->role->name} exited");

            return;
        }

        $uptime = $this->clock->now() - $state->startedAt;
        $state->failures = $this->policy->isStable($uptime) ? 1 : $state->failures + 1;
        $delay = $this->policy->delay($state->failures);
        $state->restartAt = $this->clock->now() + $delay;

        $this->log->write("[taskr:supervise] {$state->role->name} exited with code {$exitCode}, restarting in {$this->seconds($delay)} s");
    }

    private function collectOutput(): void
    {
        foreach ($this->states as $state) {
            $this->collectRoleOutput($state);
        }
    }

    private function collectRoleOutput(RoleState $state): void
    {
        foreach ($state->process?->drainOutput() ?? [] as $line) {
            $this->log->write("[{$state->role->name}] {$line['line']}", $line['stream'] === 'stderr');
        }
    }

    private function restartDueRoles(): void
    {
        foreach ($this->states as $state) {
            if ($state->process === null && $state->restartAt !== null && $this->clock->now() >= $state->restartAt) {
                $this->start($state);
            }
        }
    }

    private function beginShutdown(string $headline): void
    {
        $this->stopping = true;
        $this->stopRequested = true;
        $this->killDeadline = $this->clock->now() + $this->stopTimeout;

        $live = array_filter($this->states, fn (RoleState $state) => $state->process !== null);

        $this->log->write('[taskr:supervise] '.$headline.': stopping '.implode(', ', array_keys($live)));

        foreach ($live as $state) {
            $state->process?->signal(SIGTERM);
        }
    }

    private function killStragglers(): void
    {
        if ($this->killRequested || $this->clock->now() < $this->killDeadline) {
            return;
        }

        $this->killRequested = true;

        foreach ($this->states as $state) {
            if ($state->process !== null) {
                $this->log->write("[taskr:supervise] {$state->role->name} did not stop within {$this->seconds($this->stopTimeout)} s after SIGTERM, killing it", error: true);

                $state->process->signal(SIGKILL);
            }
        }
    }

    private function allStopped(): bool
    {
        foreach ($this->states as $state) {
            if ($state->process !== null) {
                return false;
            }
        }

        return true;
    }

    private function stateForPid(int $pid): ?RoleState
    {
        foreach ($this->states as $state) {
            if ($state->process?->pid() === $pid) {
                return $state;
            }
        }

        return null;
    }

    private function seconds(float $seconds): string
    {
        return rtrim(rtrim(number_format($seconds, 1, '.', ''), '0'), '.');
    }
}
