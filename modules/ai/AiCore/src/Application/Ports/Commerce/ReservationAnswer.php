<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** C4.2: commerce's answer to reserve/status. unknown = no decision seen (timeout/lost reply): reconcile by status. */
final readonly class ReservationAnswer
{
    private function __construct(
        public string $outcome,
        public ?string $reservationId = null,
        public ?string $leaseExpiresAt = null,
        public ?string $reason = null,
    ) {}

    public static function reserved(string $reservationId, string $leaseExpiresAt): self
    {
        return new self('reserved', $reservationId, $leaseExpiresAt);
    }

    public static function rejected(string $reason): self
    {
        return new self('rejected', reason: $reason);
    }

    public static function settled(string $state, string $reservationId): self
    {
        in_array($state, ['captured', 'released'], true) || throw new \InvalidArgumentException('Invalid settlement state.');

        return new self($state, $reservationId);
    }

    public static function unknown(string $reason): self
    {
        return new self('unknown', reason: $reason);
    }

    public static function expired(string $reservationId): self
    {
        return new self('expired', $reservationId);
    }
}
