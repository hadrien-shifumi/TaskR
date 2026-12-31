<?php

namespace App\Support\Supervisor;

/**
 * Reads the process table without procps, which the image does not ship:
 * signal 0 probes liveness, /proc gives the command line. Off Linux (a
 * development machine), ps answers the same question.
 */
final class SystemProcessProbe implements ProcessProbe
{
    public function exists(int $pid): bool
    {
        // Signal 0 probes without signalling: false means no such process.
        return posix_kill($pid, 0);
    }

    public function commandLine(int $pid): ?string
    {
        if (is_readable("/proc/{$pid}/cmdline")) {
            $commandLine = file_get_contents("/proc/{$pid}/cmdline");

            return $commandLine === false ? null : str_replace("\0", ' ', $commandLine);
        }

        $output = shell_exec('ps -o args= -p '.escapeshellarg((string) $pid));

        return is_string($output) && trim($output) !== '' ? rtrim($output, "\n") : null;
    }
}
