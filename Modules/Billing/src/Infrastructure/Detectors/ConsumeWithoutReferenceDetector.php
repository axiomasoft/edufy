<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ConsumeWithoutReferenceDetector
{
    /** @return list<string> */
    public function entryIds(): array
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.consumewithoutreferencedetector.entryIds');
        return ModelSnapshot::stringList(DB::table('bil_credit_entries')
            ->where('entry_type', 'consume')
            ->where(function (Builder $query): void {
                $query->whereNull('reference_type')
                    ->orWhereNull('reference_id');
            })
            ->orderBy('id')->pluck('id')->all());
    }
}
