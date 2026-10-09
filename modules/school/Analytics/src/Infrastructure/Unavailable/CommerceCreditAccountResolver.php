<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: commerce capability is not available in the school service until pending:C4.1; every call throws before any SQL/IO. */
final class CommerceCreditAccountResolver implements CreditAccountResolver
{
    public function resolve(CreditGateSubject $subject): ?string
    {
        throw new CapabilityUnavailable('school.commerce.credit_account_resolver.resolve', 'commerce', 'pending:C4.1');
    }
}
