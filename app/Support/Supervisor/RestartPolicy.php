<?php

namespace App\Support\Supervisor;

/**
 * How long to wait before restarting a child that died. Each death inside
 * the stability window doubles the delay, up to the cap; a child that ran
 * longer than the window before dying is treated as a first failure.
 */
final class RestartPolicy
{
    public const float BASE_DELAY = 1.0;

    public const float MAX_DELAY = 30.0;

    public const float STABLE_AFTER = 30.0;

    /**
     * @param  int  $consecutiveFailures  1 for the first death in a row
     */
    public function delay(int $consecutiveFailures): float
    {
        return min(self::MAX_DELAY, self::BASE_DELAY * (2 ** max(0, $consecutiveFailures - 1)));
    }

    public function isStable(float $uptime): bool
    {
        return $uptime >= self::STABLE_AFTER;
    }
}
