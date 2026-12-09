<?php

declare(strict_types=1);

namespace Billing\Contracts\Fulfillment;

final readonly class TutorSecondsFulfillmentRequest
{
    public function __construct(
        public string $effectKey,
        public string $ownerId,
        public string $seconds,
        public \DateTimeImmutable $paidAt,
    ) {}
}
