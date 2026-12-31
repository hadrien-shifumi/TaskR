<?php

namespace App\Support\Supervisor;

/**
 * A child process the supervisor started. The supervisor is the only one
 * reaping it (through ProcessLauncher::reap()), so this handle never waits.
 */
interface ChildProcess
{
    public function pid(): int;

    /**
     * Send a signal (SIGTERM to stop, SIGKILL to force).
     */
    public function signal(int $signal): void;

    /**
     * The complete output lines written since the last call, each on the
     * stream it was written to.
     *
     * @return list<array{stream: 'stdout'|'stderr', line: string}>
     */
    public function drainOutput(): array;

    /**
     * Release the pipes and the process handle, once the process is reaped.
     */
    public function close(): void;
}
