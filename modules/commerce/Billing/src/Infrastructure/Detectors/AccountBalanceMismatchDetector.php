<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class AccountBalanceMismatchDetector
{
    /** @return list<string> */
    public function accountIds(): array
    {
        OwnerAdmission::require('commerce.infrastructure.detectors.accountbalancemismatchdetector.accountIds');

        return ModelSnapshot::stringList(DB::table('bil_credit_accounts as account')
            ->whereExists(function (Builder $query): void {
                $query->select(DB::raw('1'))
                    ->from('bil_credit_entries as entry')
                    ->whereColumn('entry.account_id', 'account.id');
            })
            ->where(
                DB::raw('account.balance::numeric'),
                '<>',
                DB::raw('(
                    SELECT entry.balance_after::numeric
                    FROM bil_credit_entries entry
                    WHERE entry.account_id = account.id
                    ORDER BY entry.seq DESC
                    LIMIT 1
                )'),
            )
            ->orderBy('account.id')->pluck('account.id')
            ->values()
            ->all());
    }
}
