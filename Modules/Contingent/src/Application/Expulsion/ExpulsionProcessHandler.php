<?php

declare(strict_types=1);

namespace Contingent\Application\Expulsion;

use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\ExpulsionProcess;
use Contingent\Domain\Events\SchoolEnrollmentClosed;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentExpulsion;
use Contingent\Domain\Models\StudentTransfer;
use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ExpulsionProcessHandler implements ExpulsionProcess
{
    public function __construct(private StateMachinePort $machines, private EnrollmentService $enrollments, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    public function request(array $payload, string $actorId): string
    {
        $enrollment = SchoolEnrollment::query()->whereKey($payload['enrollment_id'] ?? null)->firstOrFail();
        $payload = [...$payload, 'school_id' => $enrollment->school_id, 'student_id' => $enrollment->student_id];

        return $this->machines->create(edge: 'expulsion.request', subjectType: 'expulsion', payload: $payload, actorId: $actorId);
    }

    public function fire(string $edge, string $expulsionId, array $payload, string $actorId): string
    {
        return $this->machines->fire(edge: $edge, subjectType: 'expulsion', subjectId: $expulsionId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

    /** @param array<string, mixed> $payload */
    public function create(array $payload, ?string $actorId): string
    {
        $enrollment = SchoolEnrollment::query()->whereKey($payload['enrollment_id'] ?? null)->firstOrFail();
        if ($enrollment->student_id !== ($payload['student_id'] ?? null) || ! in_array($enrollment->status->value, ['active', 'academic_leave'], true)) {
            throw new LogicException('Expulsion requires an open school enrollment.');
        }
        if (StudentExpulsion::query()->where('enrollment_id', $enrollment->id)->whereIn('status', ['requested', 'in_review', 'approved'])->exists()) {
            throw new LogicException('Expulsion is already in progress.');
        }

        return StudentExpulsion::query()->create([
            'school_id' => $enrollment->school_id,
            'student_id' => $enrollment->student_id,
            'enrollment_id' => $enrollment->id,
            'basis_hint' => $payload['basis_hint'],
            'initiated_by' => $actorId,
            'reason' => $payload['reason'] ?? null,
            'requested_at' => now(),
        ])->id;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function approve(array $snapshot, array $payload): void
    {
        // The order reference belongs to the enrollment record and is written by the
        // guarded enrollment close path together with the terminal transition.
    }

    /** @param array<string, mixed> $snapshot */
    public function canFinalize(array $snapshot): bool
    {
        return SchoolEnrollment::query()->whereKey($snapshot['enrollment_id'] ?? null)->whereIn('status', ['active', 'academic_leave'])->exists()
            && ! StudentTransfer::query()
                ->where('student_id', $snapshot['student_id'] ?? null)
                ->where('from_school_id', $snapshot['school_id'] ?? null)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->exists();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function finalize(array $snapshot, array $payload): void
    {
        $expulsion = StudentExpulsion::query()->whereKey($snapshot['id'])->firstOrFail();
        $basis = $expulsion->basis_hint->value;
        $date = TypedArray::optionalString($payload, 'left_at') ?? now()->toDateString();
        $this->enrollments->closeSchoolEpisode(enrollmentId: $expulsion->enrollment_id, leftAt: $date, exitBasis: $basis, exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        StudentEnrollment::query()->where('student_id', $expulsion->student_id)->where('school_id', $expulsion->school_id)->where('is_active', true)->get()->each(fn (StudentEnrollment $row) => $this->enrollments->closeClassEnrollment(classEnrollmentId: $row->id, leftAt: $date, leftReason: $basis === 'graduation' ? 'graduation' : 'withdrawal', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id')));
        EnrollmentLeave::query()->where('enrollment_id', $expulsion->enrollment_id)->whereNull('ended_at')->get()->each(fn (EnrollmentLeave $leave) => $this->enrollments->closeLeaveEpisode(leaveId: $leave->id, endedAt: $date));
        StudentExpulsion::query()->whereKey($expulsion->id)->update(['resolved_at' => now()]);
        $actorId = TypedArray::optionalString($payload, '_actor_id');
        $this->events->publish(new SchoolEnrollmentClosed(tenant: $this->tenant, registry: $this->registry, payload: ['student_id' => $expulsion->student_id, 'enrollment_id' => $expulsion->enrollment_id, 'left_at' => $date, 'exit_basis' => $basis], actor: ['type' => 'user', 'id' => $actorId]));
    }
}
