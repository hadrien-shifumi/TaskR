<?php

namespace App\Support\Supervisor;

/**
 * Starts child processes and reports the ones that ended — any child of
 * the supervisor, a reparented orphan included — so the supervisor stays
 * the single reaper and no zombie outlives a tick.
 */
interface ProcessLauncher
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment  Added to the supervisor's own environment
     */
    public function start(array $command, array $environment): ChildProcess;

    /**
     * @return array{pid: int, exitCode: int}|null A process that ended since the last call, or null
     */
    public function reap(): ?array;
}
