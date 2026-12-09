<?php

declare(strict_types=1);

namespace Billing\Contracts\Fulfillment;

final readonly class CreditPackFulfillmentRequest
{
    public function __construct(
        public string $effectKey,
        public string $ownerType,
        public string $ownerId,
        public string $creditsMinor,
        public ?int $expiresAfterDays,
        public \DateTimeImmutable $paidAt,
    ) {}
}
