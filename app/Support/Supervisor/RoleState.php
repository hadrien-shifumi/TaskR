<?php

namespace App\Support\Supervisor;

/**
 * What the supervisor remembers of one role between two ticks.
 */
final class RoleState
{
    public ?ChildProcess $process = null;

    public float $startedAt = 0.0;

    public int $failures = 0;

    public ?float $restartAt = null;

    public function __construct(public readonly Role $role) {}
}
