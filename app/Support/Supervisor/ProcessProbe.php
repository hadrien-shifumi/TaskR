<?php

namespace App\Support\Supervisor;

/**
 * What the health check may ask the operating system about a process.
 */
interface ProcessProbe
{
    /**
     * Whether a process with this pid exists (a zombie does not count).
     */
    public function exists(int $pid): bool;

    /**
     * The process's command line, or null when it cannot be read.
     */
    public function commandLine(int $pid): ?string;
}
