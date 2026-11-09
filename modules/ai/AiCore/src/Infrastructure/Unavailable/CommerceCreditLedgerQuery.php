<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use DateTimeInterface;
use Edufy\Runtime\CapabilityUnavailable;

/** Missing Commerce configuration refuses read-only reports and audits before IO. */
final class CommerceCreditLedgerQuery implements CreditLedgerQuery
{
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable
    {
        throw new CapabilityUnavailable('ai.commerce.credit_ledger_query.entriesFor', 'commerce', 'wire_not_configured');
    }
}
