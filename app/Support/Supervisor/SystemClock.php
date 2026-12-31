<?php

namespace App\Support\Supervisor;

/**
 * The real clock: monotonic time, and a sleep that returns early when a
 * signal is handled — which is how a stop request interrupts the tick.
 */
final class SystemClock implements Clock
{
    public function now(): float
    {
        return hrtime(true) / 1e9;
    }

    public function sleep(float $seconds): void
    {
        usleep((int) round($seconds * 1_000_000));
    }
}
