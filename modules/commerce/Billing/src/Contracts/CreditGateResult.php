<?php

declare(strict_types=1);

namespace Billing\Contracts;

final readonly class CreditGateResult
{
    public function __construct(
        public string $status,
        public ?string $reservationId = null,
    ) {
        if (! in_array($status, ['reserved', 'denied', 'unpriced'], true)) {
            throw new \InvalidArgumentException('CreditGateResult status must be reserved, denied, or unpriced.');
        }
    }

    public function isUnpriced(): bool
    {
        return $this->status === 'unpriced';
    }

    public function isDenied(): bool
    {
        return $this->status === 'denied';
    }
}
