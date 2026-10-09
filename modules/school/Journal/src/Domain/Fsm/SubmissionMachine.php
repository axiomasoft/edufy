<?php

declare(strict_types=1);

namespace Journal\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;
use Journal\Application\Marks\JournalEvents;
use Journal\Domain\Events\HomeworkReturned;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;
use LogicException;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class SubmissionMachine
{
    public function __construct(private JournalPolicy|Closure|null $policy = null, private JournalEvents|Closure|null $events = null) {}

    /**
     * @param  Closure(): self  $resolve  Resolve scoped collaborators at execution, not provider boot.
     * @return list<NamedTransition>
     */
    public function transitions(Closure $resolve): array
    {
        $allow = static fn (): bool => true;
        $isSubmissionStudent = static fn (?string $actorId, array $snapshot): bool => $actorId !== null && $actorId === $snapshot['student_id'];
        $canReview = static function (?string $actorId, array $snapshot) use ($resolve): bool {
            app(CompositionManifest::class)->requireCapability('school.journal.submission.policy');

            return $resolve()->canReview(actorId: $actorId, snapshot: $snapshot);
        };
        $isScheduler = static fn (?string $actorId): bool => $actorId === null;

        return [
            new NamedTransition(name: 'submission.submit', from: ['assigned', 'late'], to: 'submitted', guard: static fn (array $snapshot): bool => $snapshot['submitted_at'] !== null, policy: $isSubmissionStudent, action: $allow),
            new NamedTransition(name: 'submission.mark_late', from: ['assigned'], to: 'late', guard: static fn (array $snapshot): bool => $resolve()->isOverdue($snapshot), policy: $isScheduler, action: $allow),
            // AiCore attests completed homework_check via ai_task_id and mirrored preview.
            new NamedTransition(name: 'submission.ai_checked', from: ['submitted'], to: 'ai_checked', guard: static fn (array $snapshot): bool => is_string($snapshot['ai_task_id'] ?? null) && $snapshot['ai_task_id'] !== '' && is_array($snapshot['ai_feedback'] ?? null), policy: $isScheduler, action: $allow),
            new NamedTransition(name: 'submission.review_without_ai', from: ['submitted'], to: 'teacher_reviewed', guard: $allow, policy: $canReview, action: $allow),
            new NamedTransition(name: 'submission.review_ai', from: ['ai_checked'], to: 'teacher_reviewed', guard: $allow, policy: $canReview, action: $allow),
            new NamedTransition(name: 'submission.return', from: ['late', 'teacher_reviewed'], to: 'returned', guard: static fn (array $snapshot): bool => $resolve()->hasReturnMark($snapshot), policy: static fn (?string $actorId, array $snapshot): bool => $actorId === $snapshot['reviewed_by'] && $canReview($actorId, $snapshot), action: static function (array $snapshot) use ($resolve): void {
                app(CompositionManifest::class)->requireCapability('school.journal.submission.events');
                $resolve()->publishReturn($snapshot);
            }),
        ];
    }

    /** @return class-string<Submission> */
    public function model(): string
    {
        return Submission::class;
    }

    /** @param array<array-key, mixed> $snapshot */
    private function canReview(?string $actorId, array $snapshot): bool
    {
        app(CompositionManifest::class)->requireCapability('school.journal.submission.policy');
        $assignment = Assignment::query()->whereKey($snapshot['assignment_id'])->first();
        if ($actorId === null || $assignment === null || $assignment->school_id !== $snapshot['school_id'] || ! is_string($assignment->getAttribute('class_subject_id'))) {
            return false;
        }
        $this->policy()->write(actorId: $actorId, subjectId: $assignment->getAttribute('class_subject_id'));

        return true;
    }

    /** @param array<array-key, mixed> $snapshot */
    private function isOverdue(array $snapshot): bool
    {
        $assignment = Assignment::query()->whereKey($snapshot['assignment_id'])->first();

        $dueAt = $assignment?->getAttribute('due_at');

        return $assignment !== null && $assignment->school_id === $snapshot['school_id'] && $dueAt instanceof \DateTimeInterface && $dueAt <= now();
    }

    /** @param array<array-key, mixed> $snapshot */
    private function hasReturnMark(array $snapshot): bool
    {
        if (! is_string($snapshot['mark_id']) || ! is_string($snapshot['reviewed_by']) || $snapshot['reviewed_at'] === null) {
            return false;
        }
        $assignment = Assignment::query()->whereKey($snapshot['assignment_id'])->first();

        return $assignment !== null && $assignment->school_id === $snapshot['school_id']
            && Mark::query()->whereKey($snapshot['mark_id'])
                ->where(column: 'school_id', operator: '=', value: $snapshot['school_id'])
                ->where(column: 'student_id', operator: '=', value: $snapshot['student_id'])
                ->where(column: 'submission_id', operator: '=', value: $snapshot['id'])
                ->where(column: 'assignment_id', operator: '=', value: $assignment->id)
                ->where(column: 'class_subject_id', operator: '=', value: $assignment->getAttribute('class_subject_id'))
                ->where(column: 'class_session_id', operator: '=', value: $assignment->class_session_id)
                ->where(column: 'mark_kind', operator: '=', value: 'homework')
                ->where(column: 'graded_by', operator: '=', value: $snapshot['reviewed_by'])
                ->exists();
    }

    /** @param array<array-key, mixed> $snapshot */
    private function publishReturn(array $snapshot): void
    {
        app(CompositionManifest::class)->requireCapability('school.journal.submission.events');
        if (! is_string($snapshot['reviewed_by'])) {
            throw new LogicException('Возврат требует проверившего сотрудника.');
        }
        $this->events()->publish(class: HomeworkReturned::class, payload: ['submission_id' => $snapshot['id'], 'assignment_id' => $snapshot['assignment_id'], 'mark_id' => $snapshot['mark_id'], 'student_id' => $snapshot['student_id']], actorId: $snapshot['reviewed_by']);
    }
    private function policy(): JournalPolicy
    {
        app(CompositionManifest::class)->requireCapability('school.journal.submission.policy');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(JournalPolicy::class));
    }
    private function events(): JournalEvents
    {
        app(CompositionManifest::class)->requireCapability('school.journal.submission.events');
        $dependency = $this->events;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(JournalEvents::class));
    }
}
