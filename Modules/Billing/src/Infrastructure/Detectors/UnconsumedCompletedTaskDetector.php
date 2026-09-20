<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use AiCore\Domain\Models\AiTask;
use Platform\Domain\Models\ModelSnapshot;

final readonly class UnconsumedCompletedTaskDetector
{
    /** @return list<string> */
    public function taskIds(): array
    {
        return ModelSnapshot::stringList(AiTask::query()
            ->where('status', 'completed')
            ->where('credits_cost', '>', 0)
            ->whereNull('credit_entry_id')
            ->where('finished_at', '<=', now()->subMinutes(5))
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }
}
