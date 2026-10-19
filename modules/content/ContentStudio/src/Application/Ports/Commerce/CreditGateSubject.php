<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditGateSubject (owner: commerce); requires the owning protocol configuration. */
final readonly class CreditGateSubject
{
    public function __construct(
        public ?string $schoolId = null,
        public ?string $userId = null,
    ) {}
}
