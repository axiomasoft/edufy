<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class ManualEntryViolationDetector
{
    /** @return list<string> */
    public function entryIds(): array
    {
        OwnerAdmission::require('commerce.infrastructure.detectors.manualentryviolationdetector.entryIds');

        return ModelSnapshot::stringList(DB::table('bil_credit_entries')
            ->where('entry_type', 'adjustment')
            ->where(function (Builder $query): void {
                $query->whereNull('comment')
                    ->orWhere('comment', '');
            })
            ->orderBy('id')->pluck('id')->all());
    }
}
