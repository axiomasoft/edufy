<?php

declare(strict_types=1);

namespace Journal\Application\Marks;

use Contingent\Contracts\JournalStudentReader;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\GradeCategory;
use Journal\Domain\Models\Submission;
use SchoolOrg\Contracts\JournalSubjectData;
use SchoolOrg\Contracts\JournalSubjectReader;

final readonly class MarkRules
{
    public function __construct(private MarkValueValidator $values, private JournalSubjectReader $subjects, private JournalStudentReader $students) {}

    /** @return array<string, mixed> */
    public function attributes(MarkInput $input, JournalSubjectData $subject): array
    {
        if (! in_array($input->kind, ['current', 'homework', 'test', 'quiz'], true)
            || $subject->scaleId !== $input->scaleId
            || ! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $input->weight) || (float) $input->weight <= 0
            || $input->comment !== null && mb_strlen($input->comment) > 255) {
            throw new JournalException('Вид оценки, шкала, вес или комментарий недопустимы.');
        }
        $this->validateReferences(input: $input, subject: $subject);
        $date = now()->toDateString();
        if ($input->classSessionId !== null) {
            $session = ClassSession::query()->findOrFail($input->classSessionId);
            if ($session->class_subject_id !== $input->classSubjectId || $session->status !== 'held') {
                throw new JournalException('Оценка требует проведённого урока этого преподавания.');
            }
            $date = $session->date->toDateString();
        }
        if (! $this->students->enrolled(studentId: $input->studentId, date: $date, classId: $subject->classId)
            || $subject->groupId !== null && ! $this->subjects->groupContains(groupId: $subject->groupId, studentId: $input->studentId, date: $date)) {
            throw new JournalException('Ученик не относится к аудитории преподавания на дату урока.');
        }
        $resolution = $this->subjects->resolveTerms(subjectId: $input->classSubjectId, date: $date);
        if (! $resolution->isUnambiguous()) {
            throw new JournalException('Для даты оценки должен существовать ровно один применимый учебный период.');
        }
        $term = $resolution->term();
        if ($term === null) {
            throw new JournalException('Для даты оценки должен существовать ровно один применимый учебный период.');
        }
        if ($input->termId !== null && $input->termId !== $term->id) {
            throw new JournalException('Период не соответствует преподаванию и дате урока.');
        }
        if ($input->categoryId !== null && ! GradeCategory::query()->whereKey($input->categoryId)->where(column: 'is_active', operator: '=', value: true)->exists()) {
            throw new JournalException('Категория недоступна в текущей школе.');
        }

        return ['student_id' => $input->studentId, 'class_subject_id' => $input->classSubjectId, 'class_session_id' => $input->classSessionId, 'assignment_id' => $input->assignmentId, 'submission_id' => $input->submissionId, 'term_id' => $term->id, 'mark_kind' => $input->kind, 'value' => $input->value, 'numeric_value' => $this->values->numericValue(scaleId: $input->scaleId, value: $input->value), 'scale_id' => $input->scaleId, 'category_id' => $input->categoryId, 'weight' => $input->weight, 'comment' => $input->comment];
    }

    public function validateReferences(MarkInput $input, JournalSubjectData $subject): void
    {
        if ($input->submissionId !== null) {
            $submission = Submission::query()->whereKey($input->submissionId)->sharedLock()->first();
            if ($input->assignmentId === null || $submission === null
                || $submission->school_id !== $subject->schoolId
                || $submission->student_id !== $input->studentId
                || $submission->assignment_id !== $input->assignmentId) {
                throw new JournalException('Сдача должна принадлежать ученику, заданию и школе оценки.');
            }
        }
        if ($input->assignmentId === null) {
            return;
        }
        $assignment = Assignment::query()->whereKey($input->assignmentId)->sharedLock()->first();
        if ($assignment === null || $assignment->school_id !== $subject->schoolId
            || $assignment->getAttribute('class_subject_id') !== $input->classSubjectId
            || $assignment->class_session_id !== $input->classSessionId
            || $assignment->student_id !== null && $assignment->student_id !== $input->studentId
            || $assignment->class_id !== null && $assignment->class_id !== $subject->classId
            || $assignment->study_group_id !== null && $assignment->study_group_id !== $subject->groupId) {
            throw new JournalException('Задание должно соответствовать школе, ученику, преподаванию и уроку оценки.');
        }
    }

    public function correctionValue(string $scaleId, string $value): ?string
    {
        return $this->values->numericValue(scaleId: $scaleId, value: $value);
    }
}
