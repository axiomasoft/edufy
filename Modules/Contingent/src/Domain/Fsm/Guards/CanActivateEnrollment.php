<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Guards;

use Contingent\Application\Support\TypedArray;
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
        $schoolId = TypedArray::string($payload, 'school_id');
        $studentId = TypedArray::string($payload, 'student_id');
        $this->tenant->assertSchool($schoolId);
        if (! Str::isUuid($studentId) || ! $this->accounts->exists($studentId)) {
            throw new EnrollmentException('student-account-not-found');
        }
        $form = EducationForm::tryFrom(TypedArray::string($payload, 'education_form'));
        if ($form === null) {
            throw new EnrollmentException('education-form-invalid');
        }
        $enrolledAt = TypedArray::string($payload, 'enrolled_at');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $enrolledAt);
        if ($date === false || $date->format('Y-m-d') !== $enrolledAt || $enrolledAt > now()->toDateString()) {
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
            if ($class === null || $class->schoolId !== $schoolId) {
                throw new EnrollmentException('class-not-in-school');
            }
        }
        // Пачка/школа не блокируется: сериализуется только одна пара student/school.
        DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['enrollment:'.$schoolId.':'.$studentId]);
        if (SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $studentId)->whereIn(column: 'status', values: ['active', 'academic_leave'])->exists()) {
            throw new EnrollmentException('active-school-enrollment-exists');
        }

        return true;
    }
}
