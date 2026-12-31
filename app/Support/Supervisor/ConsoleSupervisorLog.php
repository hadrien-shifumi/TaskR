<?php

namespace App\Support\Supervisor;

/**
 * The container's own streams: supervisor events go to stderr, children's
 * output to the stream they wrote to, so `docker logs` shows one timeline.
 */
final class ConsoleSupervisorLog implements SupervisorLog
{
    public function write(string $line, bool $error = false): void
    {
        fwrite($error ? STDERR : STDOUT, $line."\n");
    }
}
