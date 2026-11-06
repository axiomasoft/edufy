<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use LogicException;

final readonly class RunPaymentGuard
{
    public function captured(AiTask $task): bool
    {
        if (bccomp($task->credits_cost, '0', 4) <= 0 && $task->reservation_id === null) {
            return true;
        }

        if ($task->reservation_id === null) {
            return false;
        }
        $intent = AiRunIntent::query()
            ->where('ai_run_intents.school_id', $task->school_id)->where('task_id', $task->id)
            ->where('reservation_id', $task->reservation_id)->where('state', 'captured')
            ->where('settlement_action', 'capture')->where('settlement_outcome', 'confirmed')->first();

        return $intent !== null && RunIntentBinding::matchesTask($task, $intent);
    }

    public function assertCaptured(AiTask $task): void
    {
        $this->captured($task) || throw new LogicException('Paid AI output requires a confirmed Commerce capture.');
    }
}
