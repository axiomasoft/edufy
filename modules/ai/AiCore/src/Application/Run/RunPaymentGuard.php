<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final readonly class RunPaymentGuard implements PaymentGuardPort
{
    /** Reads and confirmations never spend a second publication. */
    public function captured(AiTask $task): bool
    {
        if ($task->reservation_id === null) {
            return self::free($task);
        }
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $task->school_id)
            ->where('task_id', $task->id)->first();

        return $intent !== null && $this->visible($task, $intent);
    }

    private static function free(AiTask $task): bool
    {
        return $task->pricing_decision === 'free' && $task->reservation_id === null && $task->credit_account_id === null;
    }

    public static function allows(AiTask $task, AiRunIntent $intent, AiRunExecution $execution): bool
    {
        return $task->pricing_decision === 'paid' && $intent->pricing_decision === 'paid' && $intent->state === 'captured'
            && $intent->settlement_action === 'capture' && $intent->settlement_outcome === 'confirmed'
            && $intent->settlement_basis === 'metered' && $intent->settlement_operation_id === $execution->id
            && $intent->protocol_version === ($intent->controllm_plan === null ? 'v1' : 'v2')
            && RunIntentBinding::matchesExecution($execution, $task, $intent)
            && self::matchesRevision($task, $intent, $execution);
    }

    public static function matchesRevision(AiTask $task, AiRunIntent $intent, AiRunExecution $execution): bool
    {
        return $intent->task_revision > 0 && $task->task_revision === $intent->task_revision
            && $intent->prompt_hash === hash('sha256', $execution->prompt)
            && $intent->route === self::route($execution->agent_code);
    }

    public static function route(string $agent): string
    {
        return $agent.':'.config('aicore.llm.driver');
    }

    private function visible(AiTask $task, AiRunIntent $intent): bool
    {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $task->school_id)
            ->where('task_id', $task->id)->first();

        return $execution !== null && self::allows($task, $intent, $execution)
            && DB::table('ai_publications')->where(['tenant_scope' => 'school:'.$task->school_id,
                'intent_id' => $intent->id, 'intent_version' => $intent->intent_version,
                'task_id' => $task->id, 'task_revision' => $task->task_revision, 'delivery_id' => $execution->id])->exists();
    }

    public function assertCaptured(AiTask $task): void
    {
        $this->captured($task) || throw new LogicException('AI output requires an admitted publication.');
    }

    public function assertAdmittedForPublication(AiTask $task, ?AiRunIntent $intent): void
    {
        // Journey calls this for both delivery and history. Only the settlement writer creates the publication.
        if ($intent === null && self::free($task)) {
            return;
        }
        if ($intent !== null && $intent->task_id === $task->id && $intent->school_id === $task->school_id
            && $intent->reservation_id !== null && $intent->reservation_id === $task->reservation_id) {
            $current = AiRunIntent::query()->where('ai_run_intents.school_id', $task->school_id)
                ->whereKey($intent->id)->where('intent_version', $intent->intent_version)->first();
            if ($current !== null && $this->visible($task, $current)) {
                return;
            }
        }

        throw new LogicException('AI output is not available for delivery.');
    }

    /** The caller holds the execution and task locks through the actual output write. */
    public function publish(AiTask $task, AiRunExecution $execution, string $intentId): void
    {
        DB::transactionLevel() > 0 || throw new LogicException('Publication requires the output transaction.');
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $task->school_id)
            ->whereKey($intentId)->sharedLock()->firstOrFail();
        if ($execution->state !== AiRunExecution::READY || ! self::allows($task, $intent, $execution)) {
            throw new LogicException('Unconfirmed or mismatched AI publication.');
        }
        DB::table('ai_publications')->insert([
            'publication_id' => (string) Str::uuid7(), 'tenant_scope' => 'school:'.$task->school_id,
            'intent_id' => $intent->id, 'intent_version' => $intent->intent_version,
            'task_id' => $task->id, 'task_revision' => $task->task_revision, 'delivery_id' => $execution->id,
        ]);
    }
}
