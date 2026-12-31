<?php

namespace App\Support\Supervisor;

/**
 * The health of the single container: every role's process is alive and is
 * the process the supervisor started, and the web server answers. Pure
 * decisions over three ports (pid files, process probe, web probe): a
 * zombie or a pid reused by another process is not a running role.
 */
final class SupervisorHealth
{
    /**
     * @param  array<string, string>  $roles  Role name => the fragment of its command line that identifies it
     */
    public function __construct(
        private readonly PidFiles $pidFiles,
        private readonly ProcessProbe $processes,
        private readonly WebProbe $web,
        private readonly array $roles,
        private readonly string $webUrl,
    ) {}

    /**
     * One line per finding, in the order a reader meets them.
     *
     * @return array{healthy: bool, report: list<string>}
     */
    public function check(): array
    {
        $report = [];
        $healthy = true;

        foreach ($this->roles as $role => $marker) {
            $pid = $this->pidFiles->read($role);
            $running = $pid !== null && $this->processes->exists($pid) && str_contains($this->processes->commandLine($pid) ?? '', $marker);
            $healthy = $healthy && $running;

            $report[] = match (true) {
                $running => "{$role} running",
                $pid === null && is_file($this->pidFiles->path($role)) => "{$role} not running (pid file unreadable)",
                $pid === null => "{$role} not running (no pid file)",
                ! $this->processes->exists($pid) => "{$role} not running (pid {$pid} ended)",
                default => "{$role} not running (pid {$pid} is not {$marker})",
            };
        }

        $answering = $this->web->responds($this->webUrl);
        $healthy = $healthy && $answering;

        $report[] = $answering ? 'web answering' : "web not answering at {$this->webUrl}";

        return ['healthy' => $healthy, 'report' => $report];
    }
}
