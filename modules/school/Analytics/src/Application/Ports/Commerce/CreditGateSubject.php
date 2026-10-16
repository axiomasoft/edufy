<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditGateSubject (owner: commerce); current owner read at C4.2. */
final readonly class CreditGateSubject
{
    public function __construct(
        public ?string $schoolId = null,
        public ?string $userId = null,
    ) {}
}
