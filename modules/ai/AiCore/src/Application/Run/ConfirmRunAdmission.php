<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Models\AiTask;
use Edufy\Wire\Deadline;
use Illuminate\Validation\ValidationException;

/** Current consent is observed before the wire registry transaction; task identity is checked again under lock. */
final readonly class ConfirmRunAdmission
{
    private function __construct(
        private string $taskId,
        private string $actorId,
        private ?string $schoolId,
        private ?string $studentId,
    ) {}

    public static function prepare(AiTask $task, string $actorId, ConfirmAgentRun $confirmation): self
    {
        $observations = RunRequestObservations::current() ?? new RunRequestObservations;
        $observations->requireBudget(Deadline::MIN_CALL_BUDGET_MS, 'ai.confirm.admission');
        $confirmation->assertAcceptanceAllowed($task, $actorId);

        return new self($task->id, $actorId, $task->school_id, $task->student_id);
    }

    public function assertCurrent(AiTask $task, string $actorId): void
    {
        if ($task->id !== $this->taskId || $actorId !== $this->actorId || $task->initiated_by !== $actorId
            || $task->school_id !== $this->schoolId || $task->student_id !== $this->studentId) {
            throw ValidationException::withMessages(['task_id' => ['Prepared confirmation authority changed.']]);
        }
    }
}
