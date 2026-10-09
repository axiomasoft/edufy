<?php

declare(strict_types=1);

namespace Contingent\Application\Leave;

use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\LeaveProcess;
use Contingent\Domain\Events\LeaveGranted;
use Contingent\Domain\Events\LeaveReturned;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\StudentEnrollment;
use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class LeaveProcessHandler implements LeaveProcess
{
    public function __construct(private StateMachinePort $machines, private EnrollmentService $enrollments, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    public function grant(string $enrollmentId, array $payload, string $actorId): string
    {
        return $this->fire(edge: 'leave.grant', subjectId: $enrollmentId, payload: $payload, actorId: $actorId);
    }

    public function fire(string $edge, string $subjectId, array $payload, string $actorId): string
    {
        $subjectType = in_array($edge, ['leave.extend', 'leave.close_episode'], true) ? 'leave_episode' : 'leave';

        return $this->machines->fire(edge: $edge, subjectType: $subjectType, subjectId: $subjectId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function grantAction(array $subject, array $payload): void
    {
        $date = $this->date($payload['starts_at'] ?? null);
        $actorId = $this->actor($payload);
        StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: TypedArray::string($subject, 'student_id'))->where(column: 'school_id', operator: '=', value: TypedArray::string($subject, 'school_id'))->where(column: 'is_active', operator: '=', value: true)->each(function (StudentEnrollment $class) use ($date, $payload): void {
            $this->enrollments->closeClassEnrollment(classEnrollmentId: $class->id, leftAt: $date, leftReason: 'academic_leave', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        });
        $leaveId = $this->machines->create(edge: 'leave.open_episode', subjectType: 'leave_episode', payload: ['enrollment_id' => TypedArray::string($subject, 'id'), 'school_id' => TypedArray::string($subject, 'school_id'), 'starts_at' => $date, 'planned_until' => $this->nullableDate($payload['planned_until'] ?? null), 'reason' => is_string($payload['reason'] ?? null) ? $payload['reason'] : null], actorId: $actorId);
        $this->enrollments->markSchoolStatus(enrollmentId: TypedArray::string($subject, 'id'), status: 'academic_leave');
        $this->events->publish(new LeaveGranted(tenant: $this->tenant, registry: $this->registry, payload: ['enrollment_id' => TypedArray::string($subject, 'id'), 'student_id' => TypedArray::string($subject, 'student_id'), 'leave_id' => $leaveId, 'starts_at' => $date], actor: ['type' => 'user', 'id' => $actorId]));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function returnAction(array $subject, array $payload): void
    {
        $date = $this->date($payload['returned_at'] ?? null);
        $leave = EnrollmentLeave::query()->where(column: 'enrollment_id', operator: '=', value: TypedArray::string($subject, 'id'))->whereNull('ended_at')->lockForUpdate()->firstOrFail();
        $this->machines->fire(edge: 'leave.close_episode', subjectType: 'leave_episode', subjectId: $leave->id, actorId: $this->actor($payload), payload: ['ended_at' => $date]);
        $this->enrollments->markSchoolStatus(enrollmentId: TypedArray::string($subject, 'id'), status: 'active');
        $this->enrollments->openClassEnrollment(studentId: TypedArray::string($subject, 'student_id'), schoolId: TypedArray::string($subject, 'school_id'), classId: $this->classId($payload), enrolledAt: $date, entryOrderId: TypedArray::optionalString($payload, 'entry_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        $this->events->publish(new LeaveReturned(tenant: $this->tenant, registry: $this->registry, payload: ['enrollment_id' => TypedArray::string($subject, 'id'), 'student_id' => TypedArray::string($subject, 'student_id'), 'leave_id' => $leave->id, 'ended_at' => $date], actor: ['type' => 'user', 'id' => $this->actor($payload)]));
    }

    /** @param array<string, mixed> $payload */
    public function openEpisode(array $payload, ?string $actorId): string
    {
        return $this->enrollments->openLeaveEpisode(enrollmentId: $this->id($payload, 'enrollment_id'), startsAt: $this->date($payload['starts_at'] ?? null), plannedUntil: $this->nullableDate($payload['planned_until'] ?? null), actorId: $actorId ?? throw new LogicException('Требуется инициатор перехода.'), reason: is_string($payload['reason'] ?? null) ? $payload['reason'] : null);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function extendEpisode(array $subject, array $payload): void
    {
        $this->enrollments->extendLeaveEpisode(leaveId: TypedArray::string($subject, 'id'), plannedUntil: $this->date($payload['planned_until'] ?? null));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function closeEpisode(array $subject, array $payload): void
    {
        $this->enrollments->closeLeaveEpisode(leaveId: TypedArray::string($subject, 'id'), endedAt: $this->date($payload['ended_at'] ?? null));
    }

    /** @param array<string, mixed> $payload */
    private function actor(array $payload): string
    {
        if (! is_string($payload['_actor_id'] ?? null)) {
            throw new LogicException('Требуется инициатор перехода.');
        }

        return $payload['_actor_id'];
    }

    /** @param array<string, mixed> $payload */
    private function classId(array $payload): string
    {
        if (! is_string($payload['class_id'] ?? null)) {
            throw new LogicException('Требуется класс приёма.');
        }

        return $payload['class_id'];
    }

    /** @param array<string, mixed> $payload */
    private function id(array $payload, string $key): string
    {
        if (! is_string($payload[$key] ?? null)) {
            throw new LogicException('Требуется UUID носителя.');
        }

        return $payload[$key];
    }

    private function nullableDate(mixed $value): ?string
    {
        return $value === null ? null : $this->date($value);
    }

    private function date(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) {
            throw new LogicException('Нужна дата YYYY-MM-DD.');
        }

        return $value;
    }
}
