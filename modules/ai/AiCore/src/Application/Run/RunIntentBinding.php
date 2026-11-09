<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CreditUnits;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;

/** The existing host task/intent custody invariant; no pricing, authorization or financial writer. */
final class RunIntentBinding
{
    public static function matchesTask(AiTask $task, AiRunIntent $intent): bool
    {
        return $task->id === $intent->task_id && $task->school_id === $intent->school_id
            && $intent->reservation_id !== null && $task->reservation_id === $intent->reservation_id
            && $task->credit_account_id === null && $intent->account_ref === 'school:'.$intent->school_id
            && $task->agent_code === $intent->agent_code
            && bccomp(bcmul($task->credits_cost, (string) CreditUnits::SCALE, 0), (string) $intent->amount_minor, 0) === 0
            && ($task->operation_id === null || $task->operation_id === $intent->operation_id)
            && ($task->request_hash === null || $task->request_hash === $intent->data_ref);
    }

    public static function matchesExecution(AiRunExecution $execution, ?AiTask $task, AiRunIntent $intent): bool
    {
        return $task !== null && self::matchesTask($task, $intent)
            && $execution->task_id === $task->id && $execution->school_id === $task->school_id
            && $execution->agent_code === $task->agent_code;
    }
}
