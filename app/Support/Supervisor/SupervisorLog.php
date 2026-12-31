<?php

namespace App\Support\Supervisor;

/**
 * Where the supervisor's own events and its children's output go.
 */
interface SupervisorLog
{
    public function write(string $line, bool $error = false): void;
}
