<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditGateSubject (owner: commerce); disposition pending:C4.1 (A2.5). */
final readonly class CreditGateSubject
{
    public function __construct(
        public ?string $schoolId = null,
        public ?string $userId = null,
    ) {}
}
