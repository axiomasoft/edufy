<?php

declare(strict_types=1);

namespace Analytics\Application\Digest;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use LogicException;

final readonly class DigestSubscriber
{
    /** @var list<string> */
    private const MARK_EVENTS = ['journal.mark.published', 'journal.mark.corrected', 'journal.homework.returned'];

    /** @var list<string> */
    private const DISPUTE_EVENTS = ['journal.dispute.opened', 'journal.dispute.resolved'];

    public function __construct(
        private ParentDigestProjector $projector,
        private TenantContext $tenant,
    ) {}

    public function handle(EventEnvelopeData $event): void
    {
        if ($event->schemaVersion !== 1) {
            throw new LogicException('Unsupported digest event schema.');
        }

        if ($event->name === 'aicore.task.completed') {
            $this->handleAiCompleted(event: $event);

            return;
        }

        if (in_array($event->name, self::MARK_EVENTS, true)) {
            $this->handleMark(event: $event);

            return;
        }

        if (in_array($event->name, self::DISPUTE_EVENTS, true)) {
            $this->handleDispute(event: $event);

            return;
        }

        throw new LogicException('Unexpected digest event: '.$event->name);
    }

    private function handleMark(EventEnvelopeData $event): void
    {
        $studentId = $event->payload['student_id'] ?? null;
        if (! is_string($studentId)) {
            throw new LogicException('Mark digest event requires student_id.');
        }

        $operation = fn (): bool => $this->projector->projectStudentEvent(
            studentId: $studentId,
            schoolId: $event->schoolId,
            at: $event->occurredAt,
        );

        $this->runInTenant(schoolId: $event->schoolId, operation: $operation);
    }

    private function handleDispute(EventEnvelopeData $event): void
    {
        $studentId = $event->payload['student_id'] ?? null;
        if (! is_string($studentId)) {
            throw new LogicException('Dispute digest event requires student_id.');
        }

        $operation = fn (): bool => $this->projector->projectStudentEvent(
            studentId: $studentId,
            schoolId: $event->schoolId,
            at: $event->occurredAt,
        );

        $this->runInTenant(schoolId: $event->schoolId, operation: $operation);
    }

    private function handleAiCompleted(EventEnvelopeData $event): void
    {
        $taskId = $event->payload['task_id'] ?? null;
        $agentCode = $event->payload['agent_code'] ?? null;
        if (! is_string($taskId) || ! is_string($agentCode)) {
            throw new LogicException('AI digest event requires task_id and agent_code.');
        }

        $operation = fn (): bool => $this->projector->projectAiTask(
            taskId: $taskId,
            agentCode: $agentCode,
            at: $event->occurredAt,
        );

        $this->runInTenant(schoolId: $event->schoolId, operation: $operation);
    }

    /** @param callable(): bool $operation */
    private function runInTenant(?string $schoolId, callable $operation): void
    {
        if ($schoolId === null) {
            $this->tenant->runFor(TenantKey::platform(), operation: $operation);

            return;
        }

        $this->tenant->runFor(new TenantKey('school', $schoolId), $operation);
    }
}
