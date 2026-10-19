<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/GateDecision (owner: commerce); requires the owning protocol configuration. */
final readonly class GateDecision
{
    public function __construct(
        public string $status,
        public ?string $accountId = null,
        public ?string $reason = null,
    ) {
        if (! in_array($status, ['reserved', 'denied'], true)) {
            throw new \InvalidArgumentException('GateDecision status must be reserved or denied.');
        }

        if ($status === 'denied' && ! in_array($reason, ['insufficient_credits', 'no_account', 'overdue_invoice'], true)) {
            throw new \InvalidArgumentException('GateDecision denial requires a typed reason.');
        }
    }

    public static function reserved(?string $accountId): self
    {
        return new self(status: 'reserved', accountId: $accountId);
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
