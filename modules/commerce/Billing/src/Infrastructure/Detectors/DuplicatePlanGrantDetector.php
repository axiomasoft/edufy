<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class DuplicatePlanGrantDetector
{
    /** @return list<string> */
    public function entryIds(): array
    {
        OwnerAdmission::require('commerce.infrastructure.detectors.duplicateplangrantdetector.entryIds');

        return ModelSnapshot::stringList(DB::table('bil_credit_entries')
            ->select('id')
            ->where('entry_type', 'plan_grant')
            ->whereIn(DB::raw('(account_id, period_key)'), function (Builder $query): void {
                $query->select('account_id', 'period_key')
                    ->from('bil_credit_entries')
                    ->where('entry_type', 'plan_grant')
                    ->whereNotNull('period_key')
                    ->groupBy('account_id', 'period_key')
                    ->havingRaw('COUNT(*) > 1');
            })
            ->orderBy('id')->pluck('id')->all());
    }
}
