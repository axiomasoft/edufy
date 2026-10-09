<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditEntryType (owner: commerce); disposition pending:C4.1 (A2.5). */
enum CreditEntryType: string
{
    case Purchase = 'purchase';
    case PlanGrant = 'plan_grant';
    case Consume = 'consume';
    case Refund = 'refund';
    case Adjustment = 'adjustment';
    case Expiry = 'expiry';
}
