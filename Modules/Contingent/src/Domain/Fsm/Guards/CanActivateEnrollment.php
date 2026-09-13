<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Guards;

use Contingent\Contracts\EnrollmentException;
use Contingent\Domain\Enums\EducationForm;
use Contingent\Domain\Models\SchoolEnrollment;
use DateTimeImmutable;
use Identity\Contracts\AccountReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Contracts\TenantContext;
use SchoolOrg\Contracts\SchoolClassReader;

final readonly class CanActivateEnrollment
{
    public function __construct(private AccountReader $accounts, private SchoolClassReader $classes, private TenantContext $tenant) {}

    /** @param array<string, mixed> $payload */
    public function check(array $payload): bool
    {
        $this->tenant->assertSchool($payload['school_id']);
        if (! Str::isUuid($payload['student_id']) || ! $this->accounts->exists($payload['student_id'])) {
            throw new EnrollmentException('student-account-not-found');
        }
        $form = EducationForm::tryFrom($payload['education_form']);
        if ($form === null) {
            throw new EnrollmentException('education-form-invalid');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $payload['enrolled_at']);
        if ($date === false || $date->format('Y-m-d') !== $payload['enrolled_at'] || $payload['enrolled_at'] > now()->toDateString()) {
            throw new EnrollmentException('enrollment-date-invalid');
        }
        // Реестр приказов и *_order_id FK создаёт P6.2. Свободные *_order_ref запрещены каноном 111.
        if (($payload['entry_order_id'] ?? null) !== null) {
            throw new EnrollmentException('enrollment-order-unavailable');
        }
        $classId = $payload['class_id'] ?? null;
        if ($form === EducationForm::FullTime && $classId === null) {
            throw new EnrollmentException('class-required');
        }
        if (in_array($form, [EducationForm::Family, EducationForm::SelfEducation], true) && $classId !== null) {
            throw new EnrollmentException('class-not-applicable');
        }
        if ($classId !== null) {
            $class = Str::isUuid($classId) ? $this->classes->get($classId) : null;
            if ($class === null || $class['school_id'] !== $payload['school_id']) {
                throw new EnrollmentException('class-not-in-school');
            }
        }
        // Пачка/школа не блокируется: сериализуется только одна пара student/school.
        DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['enrollment:'.$payload['school_id'].':'.$payload['student_id']]);
        if (SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $payload['student_id'])->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()) {
            throw new EnrollmentException('active-school-enrollment-exists');
        }

        return true;
    }
}
