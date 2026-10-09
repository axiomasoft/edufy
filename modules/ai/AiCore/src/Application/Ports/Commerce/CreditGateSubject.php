<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditGateSubject (owner: commerce); disposition pending:C4.1 (A2.4). */
final readonly class CreditGateSubject
{
    public function __construct(
        public ?string $schoolId = null,
        public ?string $userId = null,
    ) {}
}
