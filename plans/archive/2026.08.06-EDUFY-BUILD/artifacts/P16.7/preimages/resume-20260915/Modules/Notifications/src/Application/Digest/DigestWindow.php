<?php

declare(strict_types=1);

namespace Notifications\Application\Digest;

use DateInterval;
use DateTimeImmutable;

final readonly class DigestWindow
{
    public function __construct(public DateTimeImmutable $startsAt, public DateTimeImmutable $endsAt) {}

    public static function endingAt(DateTimeImmutable $endsAt, int $hours): self
    {
        if ($hours < 1) {
            throw new \InvalidArgumentException('Окно дайджеста должно быть не менее часа.');
        }

        return new self(startsAt: $endsAt->sub(new DateInterval("PT{$hours}H")), endsAt: $endsAt);
    }
}
