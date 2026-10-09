<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Application\Interactive\Context\BuildSessionContext;
use AiCore\Application\Interactive\Media\SessionCostAggregate;
use AiCore\Application\Interactive\Safety\OutputSafetyFilter;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\KnowledgeProfile;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Events\AiSessionClosed;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use Carbon\CarbonImmutable;
use LogicException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class CloseSession
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private BuildSessionContext|false|null $context = null,
        private AgentRunner|false|null $runner = null,
        private AgentTaskReader|false|null $tasks = null,
        private SocraticOutputGuard|false|null $outputGuard = null,
        private OutputSafetyFilter|false|null $outputSafety = null,
        private KnowledgeProfile|false|null $profile = null,
        private TopicResolutionPort|false|null $topics = null,
        private AuditPort|false|null $audit = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $eventRegistry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /** @return array<string, mixed> */
    public function execute(string $sessionId, ?string $actorId = null): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.closesession.execute');
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        if ($session->status === AiSessionStatus::Active) {
            try {
                \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                    edge: 'session.end',
                    subjectType: 'ai_session',
                    subjectId: $sessionId,
                    actorId: $actorId,
                    payload: ['actor_id' => $actorId],
                );
            } catch (LogicException $exception) {
                $session->refresh();
                if (! in_array($session->status, [AiSessionStatus::Ended, AiSessionStatus::Expired], true)) {
                    throw $exception;
                }
            }
        }

        return $this->guardedOutput(session: AiSession::query()->whereKey($sessionId)->firstOrFail());
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function transitionAction(array $snapshot, array $payload, string $terminalStatus): null
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.closesession.transitionAction');
        $session = AiSession::query()->whereKey($this->sessionId(snapshot: $snapshot))->firstOrFail();
        $actorId = is_string($payload['actor_id'] ?? null) ? $payload['actor_id'] : null;

        if ($session->ai_task_id === null) {
            $assembled = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->context, \AiCore\Application\Interactive\Context\BuildSessionContext::class)->build(session: $session);
            $media = $session->realtime_media_mode !== null;
            $cost = SessionCostAggregate::fromSession(session: $session);
            $handle = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->runner, \AiCore\Contracts\AgentRunner::class)->run(new AgentRunRequest(
                agentCode: $media ? AgentCode::TutorRealtimeMedia->value : AgentCode::Tutor->value,
                schoolId: (string) $session->school_id,
                input: [
                    'prompt' => $assembled['prompt'],
                    'kb_trace' => $assembled['kb_trace'],
                    'session_id' => $session->id,
                    'aggregate' => $this->aggregate(session: $session),
                    'media_cost' => $cost->toArray(),
                ],
                subjectType: 'ai_session',
                subjectId: $session->id,
                studentId: $session->student_id,
                initiatedBy: $actorId,
                externalSessionId: $session->id,
                estimate: $media ? $cost->estimate() : null,
            ));
            $output = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tasks, \AiCore\Contracts\AgentTaskReader::class)->output(taskId: $handle->taskId);
            if ($output === null) {
                throw new LogicException('Tutor AgentRunner completed without a persisted output.');
            }

            $output = $this->applySafety(session: $session, output: $output, report: true);
            $guarded = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->outputGuard, \AiCore\Domain\Sessions\Guards\SocraticOutputGuard::class)->guard(output: $output);
            if ($guarded['hit']) {
                $this->recordGuardHit(session: $session, reason: (string) $guarded['reason'], actorId: $actorId);
            }

            $session->ai_task_id = $handle->taskId;
        }

        $session->ended_at = CarbonImmutable::now();
        $session->duration_sec = (int) max(0, $session->started_at?->diffInSeconds(now()) ?? 0);
        $session->save();
        $this->updateProfile(session: $session);
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new AiSessionClosed(
            tenant: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->eventRegistry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: [
                'session_id' => $session->id,
                'task_id' => $session->ai_task_id,
                'status' => $terminalStatus,
            ],
            actor: $actorId === null ? ['type' => 'system', 'id' => null] : ['type' => 'user', 'id' => $actorId],
        ));

        return null;
    }

    /** @return array<string, mixed> */
    private function guardedOutput(AiSession $session): array
    {
        if ($session->ai_task_id === null) {
            return [];
        }

        $output = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tasks, \AiCore\Contracts\AgentTaskReader::class)->output(taskId: $session->ai_task_id);
        if ($output === null) {
            throw new LogicException('Tutor output is unavailable.');
        }

        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->outputGuard, \AiCore\Domain\Sessions\Guards\SocraticOutputGuard::class)->guard(output: $this->applySafety(session: $session, output: $output, report: false))['output'];
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function applySafety(AiSession $session, array $output, bool $report): array
    {
        if (! is_string($session->school_id) || $session->school_id === '') {
            return $output;
        }

        $flat = $this->flatten(value: $output);
        $safe = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->outputSafety, \AiCore\Application\Interactive\Safety\OutputSafetyFilter::class)->screen(
            text: $flat,
            session: $session,
            sourceRef: mb_substr('output-'.$session->id, 0, 40),
            report: $report,
        );
        if ($safe === $flat) {
            return $output;
        }

        return ['message' => $safe];
    }

    private function flatten(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (! is_array($value)) {
            return '';
        }

        return implode("\n", array_map(fn (mixed $part): string => $this->flatten(value: $part), $value));
    }

    private function updateProfile(AiSession $session): void
    {
        if ($session->discipline_id === null) {
            return;
        }

        $topic = $session->kb_topic_id === null ? null : \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->topics, \AiCore\Contracts\TopicResolutionPort::class)->resolveById(topicId: $session->kb_topic_id);
        $topicKey = $topic === null ? null : $topic->topicKey;
        $total = max(1, $session->tasks_total);
        $mastery = min(1.0, max(0.0, $session->tasks_completed / $total));
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->profile, \AiCore\Contracts\KnowledgeProfile::class)->applyRunResult(
            studentId: $session->student_id,
            disciplineId: $session->discipline_id,
            delta: new KnowledgeRunDelta(
                topic: $topicKey ?? 'interactive-session',
                subtopic: null,
                mastery: $mastery,
                errorsIncrement: max(0, $session->tasks_total - $session->tasks_completed),
                catalogTopicKey: $topicKey,
            ),
        );
    }

    private function recordGuardHit(AiSession $session, string $reason, ?string $actorId): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.closesession.recordGuardHit');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
            action: 'aicore.session.socratic_guard_hit',
            actorId: $actorId,
            schoolId: $session->school_id,
            objectType: 'ai_session',
            objectId: $session->id,
            payload: ['reason' => $reason],
        ));
        AiVlmResult::query()
            ->where('ai_session_id', $session->id)
            ->orderByDesc('triggered_at')
            ->limit(1)
            ->update(['pedagogy_tag' => 'socratic_guard_hit']);
    }

    /** @return array{tasks_total: int, tasks_completed: int, hint_requests: int, self_corrections: int, attention_avg: ?string} */
    private function aggregate(AiSession $session): array
    {
        return [
            'tasks_total' => $session->tasks_total,
            'tasks_completed' => $session->tasks_completed,
            'hint_requests' => $session->hint_requests,
            'self_corrections' => $session->self_corrections,
            'attention_avg' => $session->attention_avg,
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private function sessionId(array $snapshot): string
    {
        $id = $snapshot['id'] ?? null;
        if (! is_string($id)) {
            throw new LogicException('Session snapshot must contain an id.');
        }

        return $id;
    }
}
