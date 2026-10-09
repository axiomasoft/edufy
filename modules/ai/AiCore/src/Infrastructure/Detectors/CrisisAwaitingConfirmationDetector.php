<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\DB;

final readonly class CrisisAwaitingConfirmationDetector
{
    /** @return list<string> */
    public function taskIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.crisisawaitingconfirmationdetector.taskIds');

        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->where('agent_code', 'crisis')
            ->where('status', 'awaiting_confirmation')
            ->orderBy('id')->pluck('id')->all());
    }
}
