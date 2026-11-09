<?php

declare(strict_types=1);

namespace Government\Tests\Support;

use Government\Application\Vetting\VettingClock;
use InvalidArgumentException;

/** Frozen local observation time; remote credential/preparation expiry still uses real wall time. */
final class ControlledVettingClock implements VettingClock
{
    private int $monotonic;

    private float $wall;

    public function __construct()
    {
        $this->monotonic = hrtime(true);
        $this->wall = microtime(true);
    }

    public function monotonicNanoseconds(): int
    {
        return $this->monotonic;
    }

    public function wallSeconds(): float
    {
        return $this->wall;
    }

    public function advance(float $seconds): void
    {
        if (! is_finite($seconds) || $seconds < 0) {
            throw new InvalidArgumentException('The vetting clock only advances by finite nonnegative durations.');
        }
        $this->monotonic += (int) round($seconds * 1e9);
        $this->wall += $seconds;
    }
}
