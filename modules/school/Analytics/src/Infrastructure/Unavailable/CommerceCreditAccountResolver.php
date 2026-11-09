<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Edufy\Runtime\CapabilityUnavailable;

/** Missing Commerce configuration supplies no account selector. */
final class CommerceCreditAccountResolver implements CreditAccountResolver
{
    public function resolve(CreditGateSubject $subject): ?string
    {
        throw new CapabilityUnavailable('school.commerce.credit_account_resolver.resolve', 'commerce', 'commerce_wire_not_configured');
    }
}
