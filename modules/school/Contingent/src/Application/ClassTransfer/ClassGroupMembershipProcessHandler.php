<?php

declare(strict_types=1);

namespace Contingent\Application\ClassTransfer;

use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\ClassGroupMembershipProcess;
use Contingent\Domain\Events\ClassGroupMembershipChanged;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Contracts\ClassGroupMembershipWriter;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;

final readonly class ClassGroupMembershipProcessHandler implements ClassGroupMembershipProcess
{
    public function __construct(private StateMachinePort $machines, private ClassGroupMembershipWriter $memberships, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    /** @param array<string, mixed> $payload */
    public function assign(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'class_transfer.assign_group', subjectType: 'class_group_membership', payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function reassign(string $membershipId, array $payload, string $actorId): string
    {
        return $this->machines->fire(edge: 'class_transfer.reassign_group', subjectType: 'class_group_membership', subjectId: $membershipId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

    /** @param array<string, mixed> $payload */
    public function unassign(string $membershipId, array $payload, string $actorId): string
    {
        return $this->machines->fire(edge: 'class_transfer.unassign_group', subjectType: 'class_group_membership', subjectId: $membershipId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

    public function unassignForClassTransfer(string $studentId, string $classId, string $leftAt): void
    {
        foreach ($this->memberships->activeMembershipIds(studentId: $studentId, classId: $classId) as $membershipId) {
            $this->machines->fire(edge: 'class_transfer.unassign_group', subjectType: 'class_group_membership', subjectId: $membershipId, actorId: null, payload: ['left_at' => $leftAt, '_system_class_transfer' => true]);
        }
    }

    /** @param array<string, mixed> $payload */
    public function create(array $payload, ?string $actorId): string
    {
        $joinedAt = TypedArray::optionalString($payload, 'joined_at') ?? now()->toDateString();

        return $this->memberships->assign(
            groupId: TypedArray::string($payload, 'group_id'),
            studentId: TypedArray::string($payload, 'student_id'),
            joinedAt: $joinedAt,
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function reassignMembership(array $snapshot, array $payload): string
    {
        $leftAt = TypedArray::optionalString($payload, 'left_at') ?? now()->toDateString();
        $joinedAt = TypedArray::optionalString($payload, 'joined_at') ?? now()->toDateString();
        $membershipId = $this->memberships->reassign(
            membershipId: TypedArray::string($snapshot, 'id'),
            groupId: TypedArray::string($payload, 'group_id'),
            leftAt: $leftAt,
            joinedAt: $joinedAt,
        );
        $this->publish(
            studentId: TypedArray::string($snapshot, 'student_id'),
            membershipId: $membershipId,
            operation: 'reassigned',
            actorId: TypedArray::optionalString($payload, '_actor_id'),
        );

        return $membershipId;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function unassignMembership(array $snapshot, array $payload): void
    {
        $leftAt = TypedArray::optionalString($payload, 'left_at') ?? now()->toDateString();
        $this->memberships->unassign(membershipId: TypedArray::string($snapshot, 'id'), leftAt: $leftAt);
        if (($payload['_system_class_transfer'] ?? false) !== true) {
            $this->publish(
                studentId: TypedArray::string($snapshot, 'student_id'),
                membershipId: TypedArray::string($snapshot, 'id'),
                operation: 'unassigned',
                actorId: TypedArray::optionalString($payload, '_actor_id'),
            );
        }
    }

    /** @param array<string, mixed> $payload */
    public function canAssign(array $payload): bool
    {
        $groupId = $payload['group_id'] ?? null;
        $group = is_string($groupId)
            ? app(SchoolClassGroupReadPort::class)->findGroup($groupId, activeOnly: true)
            : null;
        $studentId = TypedArray::optionalString($payload, 'student_id');

        return $group !== null
            && $studentId !== null
            && StudentEnrollment::query()->where('student_id', $studentId)->where('class_id', $group['class_id'])->where('is_active', true)->exists()
            && $this->memberships->canAssign(groupId: $group['id'], studentId: $studentId);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canReassign(array $snapshot, array $payload): bool
    {
        $groupId = $payload['group_id'] ?? null;
        $group = is_string($groupId)
            ? app(SchoolClassGroupReadPort::class)->findGroup($groupId, activeOnly: true)
            : null;
        $studentId = TypedArray::string($snapshot, 'student_id');

        return $group !== null
            && StudentEnrollment::query()->where('student_id', $studentId)->where('class_id', $group['class_id'])->where('is_active', true)->exists()
            && $this->memberships->canReassign(membershipId: TypedArray::string($snapshot, 'id'), groupId: $group['id']);
    }

    /** @param array<string, mixed> $snapshot */
    public function canUnassign(array $snapshot): bool
    {
        return isset($snapshot['id'], $snapshot['student_id']);
    }

    private function publish(string $studentId, string $membershipId, string $operation, ?string $actorId): void
    {
        $this->events->publish(new ClassGroupMembershipChanged(tenant: $this->tenant, registry: $this->registry, payload: ['student_id' => $studentId, 'membership_id' => $membershipId, 'operation' => $operation], actor: $actorId === null ? ['type' => 'system', 'id' => null] : ['type' => 'user', 'id' => $actorId]));
    }
}
