<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use DateTimeInterface;

final class EnrollmentRevision
{
    public static function at(DateTimeInterface $time, bool $closed): int
    {
        // The carrier preserves whole seconds. Keep the persisted microsecond scale so
        // a close also fences observations written by older verifiers in that second.
        return $time->getTimestamp() * 1_000_000 + ($closed ? 999_999 : 0);
    }
}
