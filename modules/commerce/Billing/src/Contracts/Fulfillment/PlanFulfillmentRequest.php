<?php

declare(strict_types=1);

namespace Billing\Contracts\Fulfillment;

final readonly class PlanFulfillmentRequest
{
    public function __construct(
        public string $effectKey,
        public string $planVersionId,
        public string $customerRef,
        public \DateTimeImmutable $paidAt,
        public ?string $schoolId = null,
        public ?string $ministryId = null,
    ) {}
}
