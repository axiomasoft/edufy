<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** Local Commerce decision; reservation metadata comes from commerce.reservations.reserve. */
final readonly class GateDecision
{
    public function __construct(
        public string $status,
        public ?string $accountId = null,
        public ?string $reason = null,
        public ?string $reservationId = null,
        public ?string $leaseExpiresAt = null,
    ) {
        if (! in_array($status, ['reserved', 'denied'], true)) {
            throw new \InvalidArgumentException('GateDecision status must be reserved or denied.');
        }

        if ($status === 'denied' && ! in_array($reason, ['insufficient_credits', 'no_account', 'overdue_invoice'], true)) {
            throw new \InvalidArgumentException('GateDecision denial requires a typed reason.');
        }
    }

    public static function reserved(?string $accountId, ?string $reservationId = null, ?string $leaseExpiresAt = null): self
    {
        return new self(status: 'reserved', accountId: $accountId, reservationId: $reservationId, leaseExpiresAt: $leaseExpiresAt);
    }

    public static function denied(string $reason): self
    {
        return new self(status: 'denied', reason: $reason);
    }

    public function isReserved(): bool
    {
        return $this->status === 'reserved';
    }

    public function isDenied(): bool
    {
        return $this->status === 'denied';
    }
}
