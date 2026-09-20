<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use AiCore\Domain\Models\AiTask;
use Illuminate\Database\Query\JoinClause;
use Platform\Domain\Models\ModelSnapshot;

final readonly class TerminalFailureWithConsumeDetector
{
    /** @return list<string> */
    public function taskIds(): array
    {
        $taskMorph = (new AiTask)->getMorphClass();

        return ModelSnapshot::stringList(AiTask::query()
            ->from('ai_tasks as task')
            ->join('bil_credit_entries as entry', function (JoinClause $join) use ($taskMorph): void {
                $join->on('entry.reference_id', '=', 'task.id')
                    ->where('entry.reference_type', '=', $taskMorph)
                    ->where('entry.entry_type', '=', 'consume');
            })
            ->whereIn('task.status', ['failed', 'cancelled', 'rejected'])
            ->orderBy('task.id')
            ->pluck('task.id')
            ->all());
    }
}
