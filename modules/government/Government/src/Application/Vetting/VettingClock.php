<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

/** The shared monotonic/wall timeline for local vetting observation freshness. */
interface VettingClock
{
    public function monotonicNanoseconds(): int;

    public function wallSeconds(): float;
}
