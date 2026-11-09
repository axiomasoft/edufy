<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class AwaitingConfirmationSweepViolationDetector
{
    /**
     * awaiting_confirmation must never be mutated by the stale-run sweep (inv. 43).
     *
     * @return list<string>
     */
    public function taskIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.awaitingconfirmationsweepviolationdetector.taskIds');

        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->where('status', 'awaiting_confirmation')
            ->where(function (Builder $query): void {
                $query->where('error', 'timeout')
                    ->orWhereNotNull('finished_at');
            })
            ->orderBy('id')->pluck('id')->all());
    }
}
