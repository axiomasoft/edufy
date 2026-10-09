<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Billing;

use AiCore\Domain\Models\AiTask;
use AiCore\Application\Ports\Commerce\AiTaskCreditScan;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class EloquentAiTaskCreditScan implements AiTaskCreditScan
{
    /** @return list<string> */
    public function unconsumedCompletedTaskIds(): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentaitaskcreditscan.unconsumedCompletedTaskIds');
        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->where('status', 'completed')
            ->where('credits_cost', '>', 0)
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('bil_credit_entries as entry')
                    ->whereColumn('entry.reference_id', 'ai_tasks.id')
                    ->where('entry.reference_type', (new AiTask)->getMorphClass())
                    ->where('entry.entry_type', 'consume');
            })
            ->where('finished_at', '<=', now()->subMinutes(5))
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }

    /** @return list<string> */
    public function terminalTaskIdsWithConsume(): array
    {
        $taskMorph = (new AiTask)->getMorphClass();

        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentaitaskcreditscan.terminalTaskIdsWithConsume');
        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->join('bil_credit_entries as entry', function (JoinClause $join) use ($taskMorph): void {
                $join->on('entry.reference_id', '=', 'ai_tasks.id')
                    ->where('entry.reference_type', '=', $taskMorph)
                    ->where('entry.entry_type', '=', 'consume');
            })
            ->whereIn('ai_tasks.status', ['failed', 'cancelled', 'rejected'])
            ->orderBy('ai_tasks.id')
            ->pluck('ai_tasks.id')
            ->all());
    }
}
