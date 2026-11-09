<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Application\Interactive\Safety\OutputSafetyFilter;
use AiCore\Application\Profile\UpdateKnowledgeMap;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Contracts\PersonalArtifactWriter;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Events\AiSessionClosed;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Local effects after known execution/settlement and current disclosure facts. */
final readonly class FinalizeSessionClosure
{
    public function __construct(private AgentTaskReader $tasks, private UpdateKnowledgeMap $profile, private TopicResolutionPort $topics,
        private PersonalArtifactWriter $artifacts, private OutputSafetyFilter $safety, private SocraticOutputGuard $guard,
        private AuditPort $audit, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    public function execute(string $schoolId, string $sessionId, string $claimId): bool
    {
        ServiceCatalog::requireCapability('ai.application.interactive.finalizesessionclosure.execute', 'ai');
        app()->runningInConsole() || throw new LogicException('Session finalization is worker-only.');
        DB::transactionLevel() === 0 || throw new LogicException('Session finalization must start outside a transaction.');
        TenantKey::assertColumn($this->tenant, $schoolId);
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        if ($session->closure_state === 'finalized') {
            return true;
        }
        if ($session->closure_state !== 'queued' || $session->closure_claim_id !== $claimId) {
            return false;
        }
        $task = AiTask::query()->whereKey($session->ai_task_id)->firstOrFail();
        SessionClosureBinding::assertTask($session, $task);
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->where('task_id', $task->id)->sole();
        if (in_array($execution->state, [AiRunExecution::QUEUED, AiRunExecution::RUNNING, AiRunExecution::READY], true)) {
            return false;
        }
        if ($execution->state !== AiRunExecution::PUBLISHED || $task->status !== AiTaskStatus::Completed) {
            throw new LogicException('Session run has no known published completion.');
        }
        if (! $this->tasks->isAttested($task->id) || ($output = $this->tasks->output($task->id)) === null) {
            throw new LogicException('Session result lacks current payment, grant or personal consent.');
        }
        $snapshot = $session->closure_snapshot;
        $prepared = null;
        if ($snapshot['discipline_id'] !== null) {
            $topic = $snapshot['kb_topic_id'] === null ? null : $this->topics->resolveById($snapshot['kb_topic_id']);
            $aggregate = $snapshot['aggregate'];
            $prepared = $this->profile->prepare($session->student_id, $snapshot['discipline_id'], new KnowledgeRunDelta(
                topic: $topic?->topicKey ?? 'interactive-session', subtopic: null,
                mastery: min(1.0, max(0.0, $aggregate['tasks_completed'] / max(1, $aggregate['tasks_total']))),
                errorsIncrement: max(0, $aggregate['tasks_total'] - $aggregate['tasks_completed']), catalogTopicKey: $topic?->topicKey));
        }
        $operation = function () use ($session, $claimId, $task, $output, $prepared): bool {
            return DB::transaction(function () use ($session, $claimId, $task, $output, $prepared): bool {
                $current = AiSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                if ($current->closure_state === 'finalized') {
                    return true;
                }
                if ($current->closure_state !== 'queued' || $current->closure_claim_id !== $claimId || $current->ai_task_id !== $task->id) {
                    return false;
                }
                SessionClosureBinding::assertTask($current, AiTask::query()->whereKey($task->id)->firstOrFail());
                // Pure/local safety and the AI-owned crisis outbox join the once-only local commit.
                $flat = $this->flatten($output);
                $safe = $this->safety->screen($flat, $current, mb_substr('output-'.$current->id, 0, 40), report: true);
                $guarded = $this->guard->guard($safe === $flat ? $output : ['message' => $safe]);
                if ($guarded['hit']) {
                    $this->audit->write(new AuditRecord(action: 'aicore.session.socratic_guard_hit', actorId: $current->initiated_by,
                        schoolId: $current->school_id, objectType: 'ai_session', objectId: $current->id, payload: ['reason' => $guarded['reason']]));
                    AiVlmResult::query()->where('ai_session_id', $current->id)->orderByDesc('triggered_at')->limit(1)->update(['pedagogy_tag' => 'socratic_guard_hit']);
                }
                if ($prepared !== null) {
                    $this->profile->applyPrepared($prepared);
                }
                $this->events->publish(new AiSessionClosed(tenant: $this->tenant, registry: $this->registry,
                    payload: ['session_id' => $current->id, 'task_id' => $task->id, 'status' => $current->closure_snapshot['status']],
                    actor: $current->closure_snapshot['status'] === 'expired' ? ['type' => 'system', 'id' => null] : ['type' => 'user', 'id' => $current->initiated_by]));
                $current->update(['closure_state' => 'finalized', 'closure_finalized_at' => now(), 'closure_retry_at' => null, 'closure_error' => null]);

                return true;
            });
        };

        return $prepared === null ? $operation() : $this->artifacts->write($session->student_id, $schoolId, $operation);
    }

    private function flatten(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return is_array($value) ? implode("\n", array_map($this->flatten(...), $value)) : '';
    }
}
