<?php

declare(strict_types=1);

namespace Billing\Contracts;

final readonly class CreditGateSubject
{
    public function __construct(
        public ?string $schoolId = null,
        public ?string $userId = null,
    ) {}
}
