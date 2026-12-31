<?php

namespace App\Support\Supervisor;

use RuntimeException;

/**
 * Starts children with proc_open and reaps them with pcntl_waitpid: the
 * supervisor stays their single reaper, and the reaper of every process
 * reparented to it when it is PID 1 — nothing else in the process may
 * wait on these children, or an exit code goes missing.
 */
final class ProcOpenLauncher implements ProcessLauncher
{
    /**
     * stdin is /dev/null: nothing a role runs asks for input, and a prompt
     * must not hang a headless container.
     */
    private const array DESCRIPTORS = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    /** @var list<array{pid: int, exitCode: int}> */
    private array $earlyExits = [];

    public function start(array $command, array $environment): ChildProcess
    {
        $pipes = [];
        $process = proc_open($command, self::DESCRIPTORS, $pipes, getcwd(), array_map('strval', getenv()) + $environment);

        if ($process === false) {
            throw new RuntimeException('Unable to start: '.implode(' ', $command));
        }

        $status = proc_get_status($process);

        if (! $status['running']) {
            // The child ended before the supervisor could look at it, and
            // proc_get_status() reaped it on the way: pcntl_waitpid() will
            // never report it. This is the one and only report of its end.
            $this->earlyExits[] = [
                'pid' => (int) $status['pid'],
                'exitCode' => $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'],
            ];
        }

        return new ProcOpenChild($process, $pipes, (int) $status['pid']);
    }

    public function reap(): ?array
    {
        if ($this->earlyExits !== []) {
            return array_shift($this->earlyExits);
        }

        $pid = pcntl_waitpid(-1, $status, WNOHANG);

        if ($pid <= 0) {
            return null;
        }

        $exitCode = match (true) {
            pcntl_wifsignaled($status) => 128 + pcntl_wtermsig($status),
            pcntl_wifexited($status) => pcntl_wexitstatus($status),
            default => 0,
        };

        return ['pid' => $pid, 'exitCode' => $exitCode];
    }
}
