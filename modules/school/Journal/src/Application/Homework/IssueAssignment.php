<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Illuminate\Support\Facades\DB;
use Journal\Application\Marks\JournalEvents;
use Journal\Application\Policies\JournalPolicy;
use Journal\Contracts\AssignmentData;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\JournalException;
use Journal\Domain\Events\HomeworkIssued;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Contracts\JournalSubjectData;
use SchoolOrg\Contracts\JournalSubjectReader;

final readonly class IssueAssignment implements AssignmentWriter
{
    public function __construct(
        private JournalPolicy $policy,
        private ClassSubjectStudentReader $students,
        private JournalEvents $events,
        private JournalSubjectReader $subjects,
    ) {}

    public function issue(AssignmentInput $input, string $actorId): AssignmentData
    {
        return DB::transaction(function () use ($input, $actorId): AssignmentData {
            $subjectId = $input->classSubjectId;
            if ($subjectId === '') {
                throw new JournalException('Задание требует преподавание class_subject_id.');
            }
            $subject = $this->policy->write(actorId: $actorId, subjectId: $subjectId);
            $audience = array_filter([
                'class_id' => $input->classId,
                'study_group_id' => $input->studyGroupId,
                'student_id' => $input->studentId,
            ]);
            if (count($audience) !== 1
                || ! $this->matchesSubjectAudience(subjectId: $subjectId, subject: $subject, audience: $audience)
                || ($input->disciplineId !== null && $input->disciplineId !== $subject->disciplineId)) {
                throw new JournalException('Задание требует ровно одну аудиторию и дисциплину преподавания.');
            }
            $terms = $this->subjects->resolveTerms(subjectId: $subjectId, date: now()->toDateString());
            $term = $terms->term();
            if ($term === null) {
                throw new JournalException('Для выдачи задания должен существовать ровно один применимый учебный период.');
            }
            $assignment = Assignment::query()->create([
                'class_subject_id' => $subjectId,
                'class_id' => $input->classId,
                'study_group_id' => $input->studyGroupId,
                'student_id' => $input->studentId,
                'source' => $input->source,
                'description' => $input->description,
                'due_at' => $input->dueAt,
                'school_id' => $subject->schoolId,
                'discipline_id' => $subject->disciplineId,
                'created_by' => $actorId,
                'term_id' => $term->id,
            ]);
            $recipientIds = $this->recipients($assignment);
            foreach ($recipientIds as $studentId) {
                Submission::query()->create(['school_id' => $subject->schoolId, 'assignment_id' => $assignment->id, 'student_id' => $studentId, 'term_id' => $assignment->term_id, 'attempt' => 1, 'status' => 'assigned']);
            }
            $this->events->publish(class: HomeworkIssued::class, payload: ['assignment_id' => $assignment->id, 'submission_count' => count($recipientIds)], actorId: $actorId);

            return new AssignmentData(
                id: $assignment->id,
                schoolId: $assignment->school_id,
                classSubjectId: $assignment->classSubjectId(),
                classId: $assignment->class_id,
                studyGroupId: $assignment->study_group_id,
                studentId: $assignment->student_id,
                termId: $assignment->term_id,
            );
        });
    }

    /** @return list<string> */
    private function recipients(Assignment $assignment): array
    {
        if ($assignment->student_id !== null) {
            return [$assignment->student_id];
        }
        if ($assignment->class_id !== null) {
            return $this->students->studentIds(classSubjectId: $assignment->classSubjectId());
        }

        return $this->subjects->groupMemberIds(groupId: (string) $assignment->study_group_id, date: today()->toDateString());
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
}
