<?php

declare(strict_types=1);

namespace Government\Contracts;

use Closure;

/** Command-scoped owner observations consumed by vetting guards and policies. */
interface VettingOwnerFacts
{
    /** @param Closure(): bool $read */
    public function exists(string $userId, Closure $read): bool;

    /** @param Closure(): bool $read */
    public function administrator(string $userId, Closure $read): bool;

    /** @param Closure(): mixed $read */
    public function appointmentMonths(Closure $read): mixed;
}
