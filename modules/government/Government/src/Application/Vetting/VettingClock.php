<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

/**
 * The single clock of every vetting freshness window (ReviewerAdmission observations, current-prescreen guard).
 * Production: hrtime/microtime. Testing: ReviewerAdmission::advanceTestClock() moves both views forward, so expiry
 * tests age an observation without sleeping and without a wall-time budget; an observation started after an advance
 * is not aged by it. Review note D-29: replace with an injected Clock service.
 *
 * @internal
 */
final class VettingClock
{
    public static float $offset = 0.0;

    public static function hrtime(): int
    {
        return hrtime(true) + (int) (self::$offset * 1e9);
    }

    public static function microtime(): float
    {
        return microtime(true) + self::$offset;
    }
}
