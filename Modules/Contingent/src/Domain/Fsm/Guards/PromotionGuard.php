<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Guards;

use Contingent\Contracts\GiaAdmission;
use Contingent\Contracts\StudentAcademicRecordReader;
use Contingent\Domain\Fsm\PromotionState;
use Contingent\Domain\Predicates\SchoolMaxGrade;
use SchoolOrg\Contracts\SchoolClassReader;

final readonly class PromotionGuard
{
    public function __construct(
        private PromotionState $state,
        private SchoolClassReader $classes,
        private SchoolMaxGrade $maxGrade,
        private GiaAdmission $gia,
        private StudentAcademicRecordReader $records,
    ) {}

    /** @param array<string, mixed> $subject */
    public function canPromote(array $subject): bool
    {
        $class = $this->class($subject);

        return $class !== null
            && $this->isBelowMaximum(class: $class, schoolId: $subject['school_id'] ?? null)
            && ! $this->records->hasOpenAcademicDebt(studentId: $subject['student_id'], academicYearId: $class['academic_year_id']);
    }

    /** @param array<string, mixed> $subject */
    public function canGraduate(array $subject): bool
    {
        $class = $this->class($subject);
        if ($class === null || ! $this->isMaximum(class: $class, schoolId: $subject['school_id'] ?? null)) {
            return false;
        }

        return ! $this->records->hasOpenAcademicDebt(studentId: $subject['student_id'], academicYearId: $class['academic_year_id'])
            && $this->gia->isAdmitted(
                studentId: $subject['student_id'],
                academicYearId: $class['academic_year_id'],
                level: ((int) $class['grade']) <= 9 ? 'basic_general' : 'secondary_general',
            );
    }

    /** @param array<string, mixed> $subject */
    public function canPromoteConditionally(array $subject): bool
    {
        $class = $this->class($subject);

        return $class !== null
            && $this->isBelowMaximum(class: $class, schoolId: $subject['school_id'] ?? null)
            && $this->records->hasOpenAcademicDebt(studentId: $subject['student_id'], academicYearId: $class['academic_year_id']);
    }

    /** @param array<string, mixed> $subject */
    public function canClearDebt(array $subject): bool
    {
        $basis = $this->state->basis($subject);

        return $basis !== null
            && $this->isConditional($subject)
            && $this->records->allAcademicDebtsLiquidated(studentId: $basis->student_id, academicYearId: $basis->academic_year_id);
    }

    /** @param array<string, mixed> $subject */
    public function canRerouteAfterDebt(array $subject): bool
    {
        $basis = $this->state->basis($subject);

        return $basis !== null
            && $this->isConditional($subject)
            && $this->records->hasExpiredAcademicDebt(studentId: $basis->student_id, academicYearId: $basis->academic_year_id, resolutions: ['adapted_program', 'individual_plan']);
    }

    /** @param array<string, mixed> $subject */
    public function canRetainAfterDebt(array $subject): bool
    {
        $basis = $this->state->basis($subject);

        return $basis !== null
            && $this->isConditional($subject)
            && $this->records->hasExpiredAcademicDebt(studentId: $basis->student_id, academicYearId: $basis->academic_year_id, resolutions: ['repeat_year']);
    }

    /** @param array<string, mixed> $subject @return array{school_id: string, academic_year_id: string, grade: int}|null */
    private function class(array $subject): ?array
    {
        if (! is_string($subject['class_id'] ?? null) || ! is_string($subject['school_id'] ?? null) || ! is_string($subject['student_id'] ?? null)) {
            return null;
        }

        $class = $this->classes->get(classId: $subject['class_id']);
        if ($class === null || ($class['school_id'] ?? null) !== $subject['school_id'] || ! is_string($class['academic_year_id'] ?? null) || ! is_numeric($class['grade'] ?? null)) {
            return null;
        }

        return [
            'school_id' => $class['school_id'],
            'academic_year_id' => $class['academic_year_id'],
            'grade' => (int) $class['grade'],
        ];
    }

    /** @param array{school_id: string, academic_year_id: string, grade: int} $class */
    private function isBelowMaximum(array $class, mixed $schoolId): bool
    {
        return is_string($schoolId)
            && ($max = $this->maxGrade->forSchool(schoolId: $schoolId)) !== null
            && $class['grade'] < $max;
    }

    /** @param array{school_id: string, academic_year_id: string, grade: int} $class */
    private function isMaximum(array $class, mixed $schoolId): bool
    {
        return is_string($schoolId)
            && $this->maxGrade->forSchool(schoolId: $schoolId) === $class['grade'];
    }

    /** @param array<string, mixed> $subject */
    private function isConditional(array $subject): bool
    {
        return ($subject['is_active'] ?? false) === true && ($subject['conditional_promotion'] ?? false) === true;
    }
}
