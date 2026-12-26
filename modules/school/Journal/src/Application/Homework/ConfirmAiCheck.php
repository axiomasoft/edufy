<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Server\JsonCanonicalizer;
use Illuminate\Support\Facades\DB;
use Journal\Application\HomeworkDecision\PersistHomeworkDecisionEffect;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Ramsey\Uuid\Uuid;

final readonly class ConfirmAiCheck
{
    public function __construct(
        private TaskConfirmation $confirmation,
        private AgentTaskReader $tasks,
        private PersistHomeworkDecisionEffect $effects,
        private JournalPolicy $policy,
    ) {}

    public function confirm(string $submissionId, string $actorId, string $value, ?string $feedback = null): void
    {
        $submission = Submission::query()->whereKey($submissionId)->firstOrFail();
        $assignment = Assignment::query()->findOrFail($submission->assignment_id);
        $subject = $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());
        if ($subject->scaleId === null) {
            throw new JournalException('Преподаванию не назначена шкала оценивания.');
        }
        if ($submission->status->value !== 'ai_checked' || ! is_string($submission->ai_task_id)) {
            throw new JournalException('Подтверждение AI доступно только после проверки AI.');
        }
        if (DB::transactionLevel() > 0) {
            throw new CapabilityUnavailable('school.ai.task_confirmation.confirm', 'ai', 'wire:in_transaction');
        }
        if (! $this->tasks->isAwaitingConfirmation(taskId: $submission->ai_task_id)
            && $this->tasks->status(taskId: $submission->ai_task_id) !== 'completed') {
            throw new JournalException('Прогон AI должен ожидать подтверждения.');
        }

        $outputBefore = $this->tasks->output(taskId: $submission->ai_task_id);
        $operation = Uuid::uuid5(Uuid::NAMESPACE_DNS, "jrn.confirm_ai_check:{$submission->school_id}:{$submissionId}:{$submission->ai_task_id}");
        // A completed task must replay this teacher's exact decision at AI before a lost Journal commit can be recovered.
        $decision = json_decode(json_encode([$actorId, $value, $feedback, $outputBefore], JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $confirmationId = Uuid::uuid5($operation, JsonCanonicalizer::canonicalize($decision))->toString();
        $this->confirmation->confirm(taskId: $submission->ai_task_id, actorId: $actorId, operationId: $confirmationId);

        $outputAfter = $this->tasks->output(taskId: $submission->ai_task_id);
        if ($outputAfter !== $outputBefore) {
            throw new JournalException('Подтверждение не должно изменять ai_tasks.output.');
        }

        $this->effects->persist(
            schoolId: $submission->school_id, submissionId: $submissionId, actorId: $actorId, aiTaskId: $submission->ai_task_id,
            decisionOperationId: $operation->toString(), decisionKind: 'confirm_ai_check',
            markValue: $value, teacherFeedback: $feedback, requiresArchive: true,
        );
    }
}
