<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\DB;

/**
 * Inv. 41 partial until P9: credit_entry_id column and bil_credit_entries do not exist yet.
 */
final readonly class PartialConsumeLedgerDetector
{
    /**
     * Terminal failure runs that still carry a priced account (P9 will assert no consume).
     *
     * @return list<string>
     */
    public function taskIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.partialconsumeledgerdetector.taskIds');

        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->whereIn('status', AiTaskDetectorSupport::TERMINAL_FAILURE_STATUSES)
            ->where('credits_cost', '>', 0)
            ->whereNotNull('credit_account_id')
            ->orderBy('id')->pluck('id')->all());
    }
}
