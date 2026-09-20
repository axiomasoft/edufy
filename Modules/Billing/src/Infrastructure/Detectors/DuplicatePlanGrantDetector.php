<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class DuplicatePlanGrantDetector
{
    /** @return list<string> */
    public function entryIds(): array
    {
        return ModelSnapshot::stringList(DB::table('bil_credit_entries')
            ->select('id')
            ->where('entry_type', 'plan_grant')
            ->whereIn(DB::raw('(account_id, period_key)'), function (Builder $query): void {
                $query->selectRaw('account_id, period_key')
                    ->from('bil_credit_entries')
                    ->where('entry_type', 'plan_grant')
                    ->whereNotNull('period_key')
                    ->groupBy('account_id', 'period_key')
                    ->havingRaw('COUNT(*) > 1');
            })
            ->orderBy('id')->pluck('id')->all());
    }
}
