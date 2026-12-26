<?php

declare(strict_types=1);

namespace Contingent\Application\ClassTransfer;

use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\ClassGroupMembershipProcess;
use Contingent\Contracts\ClassTransferProcess;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Events\ClassEnrollmentReassigned;
use Contingent\Domain\Models\ClassTransfer;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;

final readonly class ClassTransferProcessHandler implements ClassTransferProcess
{
    public function __construct(private StateMachinePort $machines, private EnrollmentService $enrollments, private ClassGroupMembershipProcess $groups, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    public function assignClass(array $payload, string $actorId): string
    {
        $enrollment = SchoolEnrollment::query()->whereKey($payload['school_enrollment_id'] ?? null)->firstOrFail();
        TenantKey::assertColumn($this->tenant, $enrollment->school_id);

        return $this->machines->create(
            edge: 'class_transfer.assign',
            subjectType: 'class_assignment',
            payload: [...$payload, 'school_id' => $enrollment->school_id, 'student_id' => $enrollment->student_id],
            actorId: $actorId,
        );
    }

    public function request(array $payload, string $actorId): string
    {
        $enrollment = StudentEnrollment::query()->whereKey($payload['from_class_enrollment_id'] ?? null)->firstOrFail();
        $payload = [...$payload, 'school_id' => $enrollment->school_id, 'student_id' => $enrollment->student_id];

        return $this->machines->create(edge: 'class_transfer.request', subjectType: 'class_transfer', payload: $payload, actorId: $actorId);
    }

    public function fire(string $edge, string $transferId, array $payload, string $actorId): string
    {
        return $this->machines->fire(edge: $edge, subjectType: 'class_transfer', subjectId: $transferId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

    /** @param array<string, mixed> $payload */
    public function create(array $payload, ?string $actorId): string
    {
        $from = StudentEnrollment::query()->whereKey($payload['from_class_enrollment_id'] ?? null)->where('is_active', true)->firstOrFail();
        $targetId = $payload['to_class_id'] ?? null;
        $target = is_string($targetId)
            ? app(SchoolClassGroupReadPort::class)->findClass($targetId, schoolId: $from->school_id, activeOnly: true)
            : null;
        if ($target === null) {
            throw new ModelNotFoundException('Target class not found.');
        }
        if ($from->class_id === $target['id']) {
            throw new LogicException('Target class must differ from the current class.');
        }

        return ClassTransfer::query()->create(['school_id' => $from->school_id, 'student_id' => $from->student_id, 'from_class_id' => $from->class_id, 'to_class_id' => $target['id'], 'initiated_by' => $actorId, 'reason' => $payload['reason'] ?? null, 'requested_at' => now()])->id;
    }

    /** @param array<string, mixed> $snapshot */
    public function canApprove(array $snapshot): bool
    {
        $schoolOrg = app(SchoolClassGroupReadPort::class);
        $fromId = $snapshot['from_class_id'] ?? null;
        $toId = $snapshot['to_class_id'] ?? null;
        $source = is_string($fromId) ? $schoolOrg->findClass($fromId, activeOnly: true) : null;
        $target = is_string($toId) ? $schoolOrg->findClass($toId, activeOnly: true) : null;

        return $source !== null
            && $target !== null
            && $source['school_id'] === $target['school_id']
            && $source['academic_year_id'] === $target['academic_year_id'];
    }

    /** @param array<string, mixed> $payload */
    public function canAssign(array $payload): bool
    {
        $school = SchoolEnrollment::query()
            ->whereKey($payload['school_enrollment_id'] ?? null)
            ->where('school_id', $payload['school_id'] ?? null)
            ->where('student_id', $payload['student_id'] ?? null)
            ->where('status', 'active')
            ->first();
        $targetId = $payload['to_class_id'] ?? null;
        $schoolId = $payload['school_id'] ?? null;
        $target = is_string($targetId) && is_string($schoolId)
            ? app(SchoolClassGroupReadPort::class)->findClass($targetId, schoolId: $schoolId, activeOnly: true)
            : null;

        return $school !== null
            && $target !== null
            && ! StudentEnrollment::query()
                ->where('student_id', $school->student_id)
                ->where('school_id', $school->school_id)
                ->where('is_active', true)
                ->exists();
    }

    /** @param array<string, mixed> $payload */
    public function createAssignment(array $payload, ?string $actorId): string
    {
        return $this->enrollments->openClassEnrollment(
            studentId: TypedArray::string($payload, 'student_id'),
            schoolId: TypedArray::string($payload, 'school_id'),
            classId: TypedArray::string($payload, 'to_class_id'),
            enrolledAt: TypedArray::optionalString($payload, 'enrolled_at') ?? now()->toDateString(),
            entryOrderId: TypedArray::optionalString($payload, 'entry_order_id') ?? TypedArray::optionalString($payload, 'order_id'),
        );
    }

    /** @param array<string, mixed> $snapshot */
    public function canExecute(array $snapshot): bool
    {
        return $this->canApprove(snapshot: $snapshot)
            && StudentEnrollment::query()
                ->where('student_id', $snapshot['student_id'] ?? null)
                ->where('class_id', $snapshot['from_class_id'] ?? null)
                ->where('is_active', true)
                ->exists();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function execute(array $snapshot, array $payload): void
    {
        $transfer = ClassTransfer::query()->whereKey($snapshot['id'])->firstOrFail();
        $from = StudentEnrollment::query()->where('student_id', $transfer->student_id)->where('class_id', $transfer->from_class_id)->where('is_active', true)->firstOrFail();
        $date = TypedArray::optionalString($payload, 'enrolled_at') ?? now()->toDateString();
        $this->enrollments->closeClassEnrollment(classEnrollmentId: $from->id, leftAt: $date, leftReason: 'class_transfer', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $toId = $this->enrollments->openClassEnrollment(studentId: $transfer->student_id, schoolId: $transfer->school_id, classId: $transfer->to_class_id, enrolledAt: $date, entryOrderId: TypedArray::optionalString($payload, 'entry_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $this->groups->unassignForClassTransfer(studentId: $transfer->student_id, classId: $transfer->from_class_id, leftAt: $date);
        ClassTransfer::query()->whereKey($transfer->id)->update(['resolved_at' => now()]);
        $actorId = TypedArray::optionalString($payload, '_actor_id');
        $this->events->publish(new ClassEnrollmentReassigned(tenant: $this->tenant, registry: $this->registry, payload: ['student_id' => $transfer->student_id, 'from_class_enrollment_id' => $from->id, 'to_class_enrollment_id' => $toId], actor: ['type' => 'user', 'id' => $actorId]));
    }
}
