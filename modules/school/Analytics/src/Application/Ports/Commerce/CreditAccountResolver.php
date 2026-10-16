<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditAccountResolver (owner: commerce); current owner read at C4.2. */
interface CreditAccountResolver
{
    public function resolve(CreditGateSubject $subject): ?string;
}
