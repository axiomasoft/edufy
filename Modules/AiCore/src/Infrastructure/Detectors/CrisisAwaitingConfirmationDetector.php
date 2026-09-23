<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class CrisisAwaitingConfirmationDetector
{
    /** @return list<string> */
    public function taskIds(): array
    {
        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->where('agent_code', 'crisis')
            ->where('status', 'awaiting_confirmation')
            ->orderBy('id')->pluck('id')->all());
    }
}
