<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Guards;

use Contingent\Domain\Enums\EducationForm;
use Contingent\Domain\Models\SchoolEnrollment;

final class FormGuard
{
    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function canChange(array $subject, array $payload): bool
    {
        return $this->regularForm($payload['education_form'] ?? null)
            && ($payload['education_form'] ?? null) !== ($subject['education_form'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function canSwitchToAlternative(array $subject, array $payload): bool
    {
        return ($subject['status'] ?? null) === 'active'
            && $this->alternativeForm($payload['education_form'] ?? null)
            && ($payload['education_form'] ?? null) !== ($subject['education_form'] ?? null)
            && is_string($payload['class_id'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function canReturnToRegular(array $subject, array $payload): bool
    {
        return ($subject['status'] ?? null) === 'active'
            && $this->alternativeForm($subject['education_form'] ?? null)
            && is_string($payload['class_id'] ?? null);
    }

    /** @param array<string, mixed> $subject */
    public function canCloseAttestation(array $subject): bool
    {
        return SchoolEnrollment::query()
            ->where(column: 'student_id', operator: '=', value: $subject['student_id'])
            ->where(column: 'school_id', operator: '=', value: $subject['school_id'])
            ->whereIn(column: 'education_form', values: ['family', 'self_education'])
            ->whereIn(column: 'status', values: ['active', 'academic_leave'])
            ->exists();
    }

    /** @param array<string, mixed> $payload */
    public function canOpenAttestation(array $payload): bool
    {
        return is_string($payload['class_id'] ?? null)
            && is_string($payload['student_id'] ?? null)
            && is_string($payload['school_id'] ?? null)
            && SchoolEnrollment::query()->where('student_id', $payload['student_id'])
                ->where('school_id', $payload['school_id'])->where('status', 'active')
                ->whereIn('education_form', ['family', 'self_education'])->exists();
    }

    private function regularForm(mixed $form): bool
    {
        return is_string($form) && in_array($form, [EducationForm::FullTime->value, EducationForm::PartTime->value, EducationForm::Distance->value], true);
    }

    private function alternativeForm(mixed $form): bool
    {
        return is_string($form) && in_array($form, [EducationForm::Family->value, EducationForm::SelfEducation->value], true);
    }
}
