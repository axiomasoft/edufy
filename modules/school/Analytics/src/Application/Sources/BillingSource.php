<?php

declare(strict_types=1);

namespace Analytics\Application\Sources;

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditEntryType;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use DateTimeImmutable;
use Edufy\Kernel\Support\ModelSnapshot;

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

        $granted = ModelSnapshot::numericString('0');
        $consumed = ModelSnapshot::numericString('0');
        foreach ($entries as $entry) {
            if (in_array($entry->entryType, [CreditEntryType::PlanGrant, CreditEntryType::Purchase, CreditEntryType::Adjustment], true)) {
                if ((float) $entry->delta > 0) {
                    $granted = bcadd($granted, $entry->delta, scale: 4);
                }
            }
            if ($entry->entryType === CreditEntryType::Consume) {
                $consumed = bcadd($consumed, bcmul($entry->delta, '-1', scale: 4), scale: 4);
            }
        }

        if (bccomp($granted, '0', scale: 4) <= 0) {
            return null;
        }

        return number_format(num: ((float) $consumed / (float) $granted) * 100, decimals: 2, thousands_separator: '');
    }
}
