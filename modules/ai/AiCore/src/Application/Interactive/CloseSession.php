<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Application\Interactive\Media\SessionCostAggregate;
use AiCore\Application\Interactive\Safety\OutputSafetyFilter;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\SessionControl;
use Carbon\CarbonImmutable;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Str;
use LogicException;

final readonly class CloseSession
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private AgentTaskReader|false|null $tasks = null,
        private SocraticOutputGuard|false|null $outputGuard = null,
        private OutputSafetyFilter|false|null $outputSafety = null,
    ) {}

    /** @return array<string, mixed> */
    public function execute(string $sessionId, ?string $actorId = null): array
    {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.closesession.execute', 'ai');
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        if (! SessionControl::allows($actorId, $session->toArray())) {
            throw new LogicException('Session control requires its saved initiating actor.');
        }
        if ($session->status === AiSessionStatus::Active) {
            try {
                RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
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
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.closesession.transitionAction', 'ai');
        $session = AiSession::query()->whereKey($this->sessionId(snapshot: $snapshot))->firstOrFail();
        // The FSM owns the transaction. Capture local facts only; workers admit
        // and finalize the durable run after this transaction has committed.
        $session->ended_at = CarbonImmutable::now();
        $session->duration_sec = (int) max(0, $session->started_at?->diffInSeconds($session->ended_at) ?? 0);
        $session->closure_operation_id = (string) Str::uuid7();
        $session->closure_state = $session->initiated_by === null || $session->ai_task_id !== null
            ? 'operator_needed' : 'pending';
        $session->closure_error = $session->closure_state === 'operator_needed' ? 'unproven_legacy_session' : null;
        $session->closure_snapshot = [
            'student_id' => $session->student_id,
            'school_id' => $session->school_id,
            'initiated_by' => $session->initiated_by,
            'status' => $terminalStatus,
            'class_id' => $session->class_id,
            'discipline_id' => $session->discipline_id,
            'kb_topic_id' => $session->kb_topic_id,
            'cnt_module_id' => $session->cnt_module_id,
            'aggregate' => $this->aggregate(session: $session),
            'media_cost' => SessionCostAggregate::fromSession($session)->toArray(),
            'agent_code' => $session->realtime_media_mode === null ? AgentCode::Tutor->value : AgentCode::TutorRealtimeMedia->value,
        ];
        $session->save();

        return null;
    }

    /** @return array<string, mixed> */
    private function guardedOutput(AiSession $session): array
    {
        if ($session->closure_state !== 'finalized' || $session->ai_task_id === null) {
            return [];
        }

        if (! RuntimeOwnerAdmission::resolveCollaborator($this->tasks, AgentTaskReader::class)->isAttested($session->ai_task_id)) {
            throw new LogicException('Tutor result lacks current authorization.');
        }
        $output = RuntimeOwnerAdmission::resolveCollaborator($this->tasks, AgentTaskReader::class)->output(taskId: $session->ai_task_id);
        if ($output === null) {
            throw new LogicException('Tutor output is unavailable.');
        }

        return RuntimeOwnerAdmission::resolveCollaborator($this->outputGuard, SocraticOutputGuard::class)->guard(output: $this->applySafety(session: $session, output: $output, report: false))['output'];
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
        $safe = RuntimeOwnerAdmission::resolveCollaborator($this->outputSafety, OutputSafetyFilter::class)->screen(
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
