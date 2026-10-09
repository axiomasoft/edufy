<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditAccountResolver (owner: commerce); disposition pending:C4.1 (A2.5). */
interface CreditAccountResolver
{
    public function resolve(CreditGateSubject $subject): ?string;
}
