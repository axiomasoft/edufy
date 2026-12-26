<?php

declare(strict_types=1);

namespace Journal\Application\Marks;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkData;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Enums\MarkSource;
use Journal\Domain\Events\MarkCorrected;
use Journal\Domain\Events\MarkRecorded;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\Mark;
use Journal\Domain\Queries\EffectiveMarkQuery;
use SchoolOrg\Contracts\JournalSubjectData;

final readonly class CurrentMarkWriter implements MarkWriter
{
    public function __construct(
        private MarkRules $rules,
        private JournalPolicy $policy,
        private EffectiveMarkQuery $query,
        private JournalEvents $events,
        private AgentTaskReader $tasks,
    ) {}

    public function record(MarkInput $input, string $actorId): MarkData
    {
        return DB::transaction(callback: function () use ($input, $actorId): MarkData {
            $subject = $this->authorizedSubject(actorId: $actorId, subjectId: $input->classSubjectId, sessionId: $input->classSessionId);
            $attributes = $this->rules->attributes(input: $input, subject: $subject);
            $mark = Mark::query()->create(attributes: [...$attributes, 'school_id' => $subject->schoolId, 'graded_by' => $actorId, 'source' => 'manual']);
            $this->events->publish(class: MarkRecorded::class, payload: ['mark_id' => $mark->id, 'student_id' => $mark->student_id], actorId: $actorId);

            return $this->query->data(mark: $mark, rootId: $mark->id);
        });
    }

    public function correct(string $markId, string $value, string $actorId, ?string $comment = null): MarkData
    {
        try {
            return DB::transaction(callback: function () use ($markId, $value, $actorId, $comment): MarkData {
                $mark = Mark::query()->whereKey($markId)->lockForUpdate()->firstOrFail();
                if (! in_array($mark->mark_kind->value, ['current', 'homework', 'test', 'quiz'], true)) {
                    throw new JournalException('Итоговые оценки корректируются отдельным сценарием.');
                }
                if ($comment !== null && mb_strlen($comment) > 255) {
                    throw new JournalException('Комментарий не должен превышать 255 символов.');
                }
                $subject = $this->authorizedSubject(actorId: $actorId, subjectId: $mark->class_subject_id, sessionId: $mark->class_session_id);
                $this->rules->validateReferences(input: new MarkInput(studentId: $mark->student_id, classSubjectId: $mark->class_subject_id, kind: $mark->mark_kind->value, value: $value, scaleId: $mark->scale_id, classSessionId: $mark->class_session_id, assignmentId: $mark->assignment_id, submissionId: $mark->submission_id), subject: $subject);
                if (Mark::query()->where(column: 'corrects_mark_id', operator: '=', value: $markId)->exists()) {
                    throw new JournalException('Оценка уже исправлена. Обновите текущую версию.');
                }
                $root = $this->query->roots(markIds: [$markId])[$markId];
                $attributes = $mark->getAttributes();
                unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
                $attributes['value'] = $value;
                $attributes['numeric_value'] = $this->rules->correctionValue(scaleId: $mark->scale_id, value: $value);
                $attributes['comment'] = $comment;
                $attributes['graded_by'] = $actorId;
                $attributes['corrects_mark_id'] = $markId;
                $attributes['source'] = 'manual';
                $attributes['ai_task_id'] = null;
                $correction = Mark::query()->create(attributes: $attributes);
                $this->events->publish(class: MarkCorrected::class, payload: ['mark_id' => $correction->id, 'corrects_mark_id' => $markId, 'student_id' => $mark->student_id], actorId: $actorId);

                return $this->query->data(mark: $correction, rootId: $root);
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw new JournalException('Оценка уже исправлена. Обновите текущую версию.', previous: $exception);
        }
    }

    public function effective(array $rootIds): array
    {
        return $this->query->effective($rootIds);
    }

    public function recordAiConfirmed(MarkInput $input, string $actorId, string $aiTaskId): MarkData
    {
        if (! $this->tasks->isAttested(taskId: $aiTaskId)) {
            throw new JournalException('AI-подтверждённая оценка допустима только при подтверждённом ai_task_id.');
        }

        return DB::transaction(callback: function () use ($input, $actorId, $aiTaskId): MarkData {
            $subject = $this->authorizedSubject(actorId: $actorId, subjectId: $input->classSubjectId, sessionId: $input->classSessionId);
            $attributes = $this->rules->attributes(input: $input, subject: $subject);
            $mark = Mark::withoutEvents(fn (): Mark => Mark::query()->create(attributes: [
                ...$attributes,
                'school_id' => $subject->schoolId,
                'graded_by' => $actorId,
                'source' => MarkSource::AiConfirmed->value,
                'ai_task_id' => $aiTaskId,
            ]));
            $this->events->publish(class: MarkRecorded::class, payload: ['mark_id' => $mark->id, 'student_id' => $mark->student_id], actorId: $actorId);

            return $this->query->data(mark: $mark, rootId: $mark->id);
        });
    }

    private function authorizedSubject(string $actorId, string $subjectId, ?string $sessionId): JournalSubjectData
    {
        if ($sessionId === null) {
            return $this->policy->write(actorId: $actorId, subjectId: $subjectId);
        }

        $session = ClassSession::query()->findOrFail($sessionId);

        return $this->policy->writeSession(actorId: $actorId, session: $session);
    }
}
