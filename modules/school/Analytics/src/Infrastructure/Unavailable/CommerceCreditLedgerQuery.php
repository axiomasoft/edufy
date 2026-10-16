<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use DateTimeInterface;
use Edufy\Runtime\CapabilityUnavailable;

/** Missing Commerce configuration supplies no ledger facts. */
final class CommerceCreditLedgerQuery implements CreditLedgerQuery
{
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable
    {
        throw new CapabilityUnavailable('school.commerce.credit_ledger_query.entriesFor', 'commerce', 'commerce_wire_not_configured');
    }
}
