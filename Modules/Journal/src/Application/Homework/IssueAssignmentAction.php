<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Support\Facades\DB;
use Journal\Application\Marks\JournalEvents;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\JournalException;
use Journal\Domain\Events\HomeworkIssued;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Contracts\JournalSubjectData;
use SchoolOrg\Contracts\JournalSubjectReader;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;

final readonly class IssueAssignmentAction implements AssignmentWriter
{
    public function __construct(
        private JournalPolicy $policy,
        private ClassSubjectStudentReader $students,
        private JournalEvents $events,
        private JournalSubjectReader $subjects,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function issue(array $attributes, string $actorId): Assignment
    {
        return DB::transaction(function () use ($attributes, $actorId): Assignment {
            $subjectId = (string) ($attributes['class_subject_id'] ?? '');
            if ($subjectId === '') {
                throw new JournalException('Задание требует преподавание class_subject_id.');
            }
            $subject = $this->policy->write(actorId: $actorId, subjectId: $subjectId);
            $audience = array_filter([
                'class_id' => $attributes['class_id'] ?? null,
                'study_group_id' => $attributes['study_group_id'] ?? null,
                'student_id' => $attributes['student_id'] ?? null,
            ]);
            if (count($audience) !== 1
                || ! $this->matchesSubjectAudience(subjectId: $subjectId, subject: $subject, audience: $audience)
                || ($attributes['discipline_id'] ?? null) !== null && $attributes['discipline_id'] !== $this->disciplineId($subjectId)) {
                throw new JournalException('Задание требует ровно одну аудиторию и дисциплину преподавания.');
            }
            $terms = $this->subjects->resolveTerms(subjectId: $subjectId, date: now()->toDateString());
            if (! $terms->isUnambiguous()) {
                throw new JournalException('Для выдачи задания должен существовать ровно один применимый учебный период.');
            }
            $assignment = Assignment::query()->create([
                ...$attributes,
                'school_id' => $subject->schoolId,
                'discipline_id' => $this->disciplineId($subjectId),
                'created_by' => $actorId,
                'term_id' => $terms->term()->id,
            ]);
            $recipientIds = $this->recipients($assignment);
            foreach ($recipientIds as $studentId) {
                Submission::query()->create(['school_id' => $subject->schoolId, 'assignment_id' => $assignment->id, 'student_id' => $studentId, 'term_id' => $assignment->term_id, 'attempt' => 1, 'status' => 'assigned']);
            }
            $this->events->publish(class: HomeworkIssued::class, payload: ['assignment_id' => $assignment->id, 'submission_count' => count($recipientIds)], actorId: $actorId);

            return $assignment;
        });
    }

    /** @return list<string> */
    private function recipients(Assignment $assignment): array
    {
        if ($assignment->student_id !== null) {
            return [$assignment->student_id];
        }
        if ($assignment->class_id !== null) {
            return StudentEnrollment::query()->where('class_id', $assignment->class_id)->where('is_active', true)->pluck('student_id')->all();
        }

        $members = ClassGroupMember::query()
            ->where('group_id', $assignment->study_group_id)
            ->where('joined_at', '<=', today()->toDateString());
        $activeIds = (clone $members)->whereNull('left_at')->orderBy('student_id')->pluck('student_id')->all();
        $futureExitIds = (clone $members)->where('left_at', '>', today()->toDateString())->orderBy('student_id')->pluck('student_id')->all();

        return array_values(array_unique([...$activeIds, ...$futureExitIds]));
    }

    /** @param array<string, mixed> $audience */
    private function matchesSubjectAudience(string $subjectId, JournalSubjectData $subject, array $audience): bool
    {
        if (isset($audience['class_id'])) {
            return $subject->classId === $audience['class_id'];
        }
        if (isset($audience['study_group_id'])) {
            return $subject->groupId === $audience['study_group_id'];
        }

        return in_array($audience['student_id'], $this->students->studentIds(classSubjectId: $subjectId), true);
    }

    private function disciplineId(string $subjectId): string
    {
        return (string) ClassSubject::query()->findOrFail($subjectId)->discipline_id;
    }
}
