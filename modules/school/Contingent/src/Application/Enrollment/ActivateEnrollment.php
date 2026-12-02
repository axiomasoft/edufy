<?php

declare(strict_types=1);

namespace Contingent\Application\Enrollment;

use Contingent\Application\Documents\RequireEnrollmentOrder;
use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\EnrollmentData;
use Contingent\Domain\Enums\EnrollmentEntryBasis;
use Contingent\Domain\Events\Enrolled;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Infrastructure\Enrollment\EnrollmentWriteGuard;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

final readonly class ActivateEnrollment
{
    public function __construct(private StateMachinePort $machines, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant, private RequireEnrollmentOrder $orders, private EnrollmentWriteGuard $writes) {}

    public function activate(string $studentId, string $schoolId, string $educationForm, string $enrolledAt, string $actorId, ?string $classId = null, ?string $entryOrderId = null): EnrollmentData
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        $id = $this->machines->create(edge: 'enrollment.activate', subjectType: 'enrollment', payload: ['student_id' => $studentId, 'school_id' => $schoolId, 'education_form' => $educationForm, 'class_id' => $classId, 'entry_order_id' => $entryOrderId, 'enrolled_at' => $enrolledAt], actorId: $actorId);
        $school = SchoolEnrollment::query()->whereKey($id)->firstOrFail();
        $class = StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $studentId)->where(column: 'school_id', operator: '=', value: $schoolId)->where(column: 'is_active', operator: '=', value: true)->first();

        return new EnrollmentData(enrollmentId: $id, studentId: $studentId, schoolId: $schoolId, educationForm: $educationForm, entryBasis: $school->entry_basis->value, enrolledAt: $enrolledAt, classEnrollmentId: $class?->id);
    }

    /**
     * Только Action именованного ребра: SQL/model guard проверяют также frame StateMachinePort::create.
     *
     * @param  array<string, mixed>  $payload
     */
    public function persistEnrollment(array $payload, ?string $actorId): string
    {
        $this->writes->assertAllowed(insert: true, fixtures: false);
        TenantKey::assertColumn($this->tenant, TypedArray::string($payload, 'school_id'));
        $orderId = $this->orders->id(orderId: TypedArray::optionalString($payload, 'entry_order_id'), schoolId: TypedArray::string($payload, 'school_id'));
        $basis = SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: TypedArray::string($payload, 'student_id'))->where(column: 'status', operator: '=', value: 'left')->exists() ? EnrollmentEntryBasis::ReEnrollment : EnrollmentEntryBasis::Initial;
        $school = SchoolEnrollment::query()->create(attributes: ['entry_order_id' => $orderId, 'student_id' => TypedArray::string($payload, 'student_id'), 'school_id' => TypedArray::string($payload, 'school_id'), 'status' => 'active', 'education_form' => TypedArray::string($payload, 'education_form'), 'entry_basis' => $basis->value, 'enrolled_at' => TypedArray::string($payload, 'enrolled_at')]);
        $class = null;
        $classId = TypedArray::optionalString($payload, 'class_id');
        if ($classId !== null) {
            $class = StudentEnrollment::query()->create(attributes: ['entry_order_id' => $orderId, 'student_id' => TypedArray::string($payload, 'student_id'), 'school_id' => TypedArray::string($payload, 'school_id'), 'class_id' => $classId, 'enrolled_at' => TypedArray::string($payload, 'enrolled_at'), 'is_active' => true]);
        }
        $this->events->publish(new Enrolled(tenant: $this->tenant, registry: $this->registry, payload: ['enrollment_id' => $school->id, 'student_id' => TypedArray::string($payload, 'student_id'), 'education_form' => TypedArray::string($payload, 'education_form'), 'entry_basis' => $basis->value, ...($class === null ? [] : ['class_enrollment_id' => $class->id])], actor: ['type' => 'user', 'id' => $actorId]));

        return $school->id;
    }
}
