<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Application\Interactive\Context\BuildSessionContext;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/** Recovers admission with one saved operation/body; never executes a provider. */
final readonly class ProcessSessionClosure
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(private BuildSessionContext $context, private AgentRunner $runner, private FinalizeSessionClosure $finalizer, private TenantContext $tenant) {}

    public function execute(string $schoolId, string $sessionId): string
    {
        ServiceCatalog::requireCapability('ai.application.interactive.processsessionclosure.execute', 'ai');
        app()->runningInConsole() || throw new LogicException('Session closure processing is worker-only.');
        DB::transactionLevel() === 0 || throw new LogicException('Session closure processing must start outside a transaction.');
        TenantKey::assertColumn($this->tenant, $schoolId);
        $claim = DB::transaction(function () use ($sessionId, $schoolId): ?AiSession {
            // School read scope also returns platform rows; this claim is only for the requested school.
            $session = AiSession::query()->where('ai_sessions.school_id', $schoolId)->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            if (! in_array($session->status, [AiSessionStatus::Ended, AiSessionStatus::Expired], true)
                || ! in_array($session->closure_state, ['pending', 'queued'], true) || $session->closure_retry_at?->isFuture()) {
                return null;
            }
            $session->closure_claim_id = (string) Str::uuid7();
            $session->closure_attempts++;
            $session->closure_retry_at = now()->addMinutes(5);
            $session->save();

            return $session;
        });
        if ($claim === null) {
            return 'ignored';
        }
        try {
            if ($claim->closure_attempts > self::MAX_ATTEMPTS) {
                throw new LogicException('Session closure retry budget exhausted.');
            }
            if ($claim->ai_task_id === null) {
                $claim = $this->admit($claim);
            }
            if ($this->finalizer->execute($schoolId, $sessionId, $claim->closure_claim_id)) {
                return 'finalized';
            }

            return DB::transaction(function () use ($claim): string {
                $current = AiSession::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
                if ($current->closure_claim_id === $claim->closure_claim_id && $current->closure_state === 'queued') {
                    // Waiting for the separately queued provider is polling, not a failed admission/finalization attempt.
                    $current->update(['closure_attempts' => max(0, $current->closure_attempts - 1), 'closure_retry_at' => now()->addMinute(), 'closure_error' => null]);
                }

                return $current->closure_state;
            });
        } catch (Throwable) {
            return DB::transaction(function () use ($claim): string {
                $current = AiSession::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
                if ($current->closure_state === 'finalized' || $current->closure_claim_id !== $claim->closure_claim_id) {
                    return $current->closure_state;
                }
                $state = $current->closure_attempts >= self::MAX_ATTEMPTS ? 'operator_needed' : $current->closure_state;
                $current->update(['closure_state' => $state, 'closure_error' => 'closure_processing_failed',
                    'closure_retry_at' => now()->addSeconds(min(900, 60 * (2 ** min(4, $current->closure_attempts - 1))))]);

                return $state === 'operator_needed' ? $state : 'deferred';
            });
        }
    }

    private function admit(AiSession $claim): AiSession
    {
        if ($claim->closure_request === null) {
            $snapshot = $claim->closure_snapshot;
            if (! is_array($snapshot) || ! array_key_exists('class_id', $snapshot) || $claim->initiated_by === null) {
                throw new LogicException('Session closure snapshot has unproven legacy context.');
            }
            $frozen = new AiSession;
            $frozen->forceFill(['id' => $claim->id, 'school_id' => $claim->school_id, 'student_id' => $claim->student_id,
                'class_id' => $snapshot['class_id'], 'kb_topic_id' => $snapshot['kb_topic_id']]);
            $context = $this->context->build($frozen); // Content owner IO is outside local SQL locks.
            $estimate = $snapshot['agent_code'] === 'tutor_realtime_media' ? $snapshot['media_cost']['total_minutes']
                : (string) AiAgent::query()->where('code', $snapshot['agent_code'])->sole()->credit_price;
            $request = new AgentRunRequest(agentCode: $snapshot['agent_code'], schoolId: $claim->school_id,
                input: ['prompt' => $context['prompt'], 'kb_trace' => $context['kb_trace'], 'session_id' => $claim->id,
                    'aggregate' => $snapshot['aggregate'], 'media_cost' => $snapshot['media_cost']],
                subjectType: 'ai_session', subjectId: $claim->id, studentId: $claim->student_id, initiatedBy: $claim->initiated_by,
                externalSessionId: $claim->id, estimate: $estimate, operationId: $claim->closure_operation_id);
            $claim = DB::transaction(function () use ($claim, $request): AiSession {
                $current = AiSession::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
                if ($current->closure_claim_id !== $claim->closure_claim_id || $current->closure_state !== 'pending') {
                    throw new LogicException('Session closure claim changed during context preparation.');
                }
                if ($current->closure_request === null) {
                    $current->update(['closure_request' => get_object_vars($request)]);
                }

                return $current;
            });
        }
        $handle = $this->runner->run(SessionClosureBinding::request($claim));

        return DB::transaction(function () use ($claim, $handle): AiSession {
            $current = AiSession::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $task = AiTask::query()->whereKey($handle->taskId)->firstOrFail();
            SessionClosureBinding::assertTask($current, $task);
            if ($current->ai_task_id !== null && $current->ai_task_id !== $task->id) {
                throw new LogicException('Session closure already has another task.');
            }
            if ($current->closure_state === 'pending' && $current->closure_claim_id === $claim->closure_claim_id) {
                $current->update(['ai_task_id' => $task->id, 'closure_state' => 'queued']);
            }

            if ($current->closure_claim_id !== $claim->closure_claim_id) {
                throw new LogicException('Session closure claim changed during admission.');
            }

            return $current;
        });
    }
}
