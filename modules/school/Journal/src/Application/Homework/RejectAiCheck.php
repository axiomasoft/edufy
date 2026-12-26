<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Illuminate\Support\Facades\DB;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;

final readonly class RejectAiCheck
{
    public function __construct(
        private StateMachinePort $machine,
        private TaskConfirmation $confirmation,
        private AgentTaskReader $tasks,
        private JournalPolicy $policy,
        private HomeworkAiCheckObserver $observer,
    ) {}

    public function reject(string $submissionId, string $actorId, string $reason): void
    {
        $submission = Submission::query()->whereKey($submissionId)->firstOrFail();
        $assignment = Assignment::query()->findOrFail($submission->assignment_id);
        $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());

        if ($submission->status->value === 'returned') {
            throw new JournalException('Подтверждённую сдачу нельзя отклонить.');
        }

        if ($submission->status->value === 'teacher_reviewed' && $submission->ai_task_id === null) {
            return;
        }

        $status = $submission->status->value;
        $taskId = $submission->ai_task_id;
        if (! in_array($status, ['ai_checked', 'submitted'], true)) {
            throw new JournalException('Отклонение AI недоступно из текущего статуса.');
        }
        if (DB::transactionLevel() > 0) {
            throw new \LogicException('AI rejection requires a committed transaction boundary.');
        }
        $this->rejectLinkedTask(taskId: $taskId, actorId: $actorId, reason: $reason);
        $this->observer->afterStep(step: 'task');

        DB::transaction(function () use ($submissionId, $actorId, $status, $taskId): void {
            $locked = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
            if ($locked->status->value === 'teacher_reviewed' && $locked->ai_task_id === null) {
                return;
            }
            if ($locked->status->value !== $status || $locked->ai_task_id !== $taskId) {
                throw new JournalException('Состояние проверки AI изменилось.');
            }
            $this->machine->fire(
                edge: $status === 'ai_checked' ? 'submission.review_ai' : 'submission.review_without_ai',
                subjectType: 'submission', subjectId: $submissionId, actorId: $actorId,
            );
            $this->observer->afterStep(step: 'review');
            Submission::query()->whereKey($submissionId)->update(['ai_task_id' => null]);
            $this->observer->afterStep(step: 'cleared');
        });
    }

    private function rejectLinkedTask(?string $taskId, string $actorId, string $reason): void
    {
        if (! is_string($taskId) || $taskId === '') {
            throw new JournalException('Отклонение AI доступно только для ожидающего прогона.');
        }

        $status = $this->tasks->status(taskId: $taskId);
        if ($status === 'rejected') {
            return;
        }
        if ($status !== 'awaiting_confirmation') {
            throw new JournalException('Прогон AI должен ожидать подтверждения.');
        }

        $this->confirmation->reject(taskId: $taskId, actorId: $actorId, reason: $reason);
    }
}
