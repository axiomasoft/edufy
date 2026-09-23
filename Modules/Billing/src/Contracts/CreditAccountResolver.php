<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface CreditAccountResolver
{
    public function resolve(CreditGateSubject $subject): ?string;
}
