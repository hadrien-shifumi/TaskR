<?php

namespace App\Support\Supervisor;

/**
 * Time and waiting, injected so the supervision loop is testable without
 * sleeping.
 */
interface Clock
{
    /**
     * Monotonic seconds.
     */
    public function now(): float;

    /**
     * Sleeps at most the given number of seconds: a handled signal ends
     * the wait early.
     */
    public function sleep(float $seconds): void;
}
