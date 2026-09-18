<?php

declare(strict_types=1);

namespace Analytics\Application\Sources;

use Billing\Contracts\CreditAccountResolver;
use Billing\Contracts\CreditGateSubject;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Domain\Enums\CreditEntryType;
use DateTimeImmutable;

final readonly class BillingSource
{
    public function __construct(
        private CreditLedgerQuery $ledger,
        private CreditAccountResolver $accounts,
    ) {}

    public function burnRatePercent(string $schoolId, DateTimeImmutable $date): ?string
    {
        $accountId = $this->accounts->resolve(subject: new CreditGateSubject(schoolId: $schoolId, userId: null));
        if ($accountId === null) {
            return null;
        }

        $from = $date->setTime(hour: 0, minute: 0, second: 0);
        $to = $date->setTime(hour: 23, minute: 59, second: 59);
        $entries = $this->ledger->entriesFor(accountId: $accountId, from: $from, to: $to);

        $granted = '0.0000';
        $consumed = '0.0000';
        foreach ($entries as $entry) {
            if (in_array($entry->entry_type, [CreditEntryType::PlanGrant, CreditEntryType::Purchase, CreditEntryType::Adjustment], true)) {
                if ((float) $entry->delta > 0) {
                    $granted = bcadd($granted, (string) $entry->delta, scale: 4);
                }
            }
            if ($entry->entry_type === CreditEntryType::Consume) {
                $consumed = bcadd($consumed, bcmul((string) $entry->delta, '-1', scale: 4), scale: 4);
            }
        }

        if (bccomp($granted, '0', scale: 4) <= 0) {
            return null;
        }

        return number_format(num: ((float) $consumed / (float) $granted) * 100, decimals: 2, thousands_separator: '');
    }
}
