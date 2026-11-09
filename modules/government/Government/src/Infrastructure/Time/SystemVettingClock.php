<?php

declare(strict_types=1);

namespace Government\Infrastructure\Time;

use Government\Application\Vetting\VettingClock;

final readonly class SystemVettingClock implements VettingClock
{
    public function monotonicNanoseconds(): int
    {
        return hrtime(true);
    }

    public function wallSeconds(): float
    {
        return microtime(true);
    }
}
