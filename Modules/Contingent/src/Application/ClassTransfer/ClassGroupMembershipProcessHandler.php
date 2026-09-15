<?php

declare(strict_types=1);

namespace Contingent\Application\ClassTransfer;

use Contingent\Contracts\ClassGroupMembershipProcess;
use Contingent\Domain\Events\ClassGroupMembershipChanged;
use Contingent\Domain\Models\StudentEnrollment;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;
use SchoolOrg\Contracts\ClassGroupMembershipWriter;
use SchoolOrg\Domain\Models\ClassGroup;

final readonly class ClassGroupMembershipProcessHandler implements ClassGroupMembershipProcess
{
    public function __construct(private StateMachinePort $machines, private ClassGroupMembershipWriter $memberships, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    public function assign(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'class_transfer.assign_group', subjectType: 'class_group_membership', payload: $payload, actorId: $actorId);
    }

    public function reassign(string $membershipId, array $payload, string $actorId): string
    {
        return $this->machines->fire(edge: 'class_transfer.reassign_group', subjectType: 'class_group_membership', subjectId: $membershipId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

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
        return $this->memberships->assign(groupId: $payload['group_id'], studentId: $payload['student_id'], joinedAt: $payload['joined_at'] ?? now()->toDateString());
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $payload */
    public function reassignMembership(array $snapshot, array $payload): string
    {
        $membershipId = $this->memberships->reassign(membershipId: $snapshot['id'], groupId: $payload['group_id'], leftAt: $payload['left_at'] ?? now()->toDateString(), joinedAt: $payload['joined_at'] ?? now()->toDateString());
        $this->publish(studentId: $snapshot['student_id'], membershipId: $membershipId, operation: 'reassigned', actorId: $payload['_actor_id'] ?? null);

        return $membershipId;
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $payload */
    public function unassignMembership(array $snapshot, array $payload): void
    {
        $this->memberships->unassign(membershipId: $snapshot['id'], leftAt: $payload['left_at'] ?? now()->toDateString());
        if (($payload['_system_class_transfer'] ?? false) !== true) {
            $this->publish(studentId: $snapshot['student_id'], membershipId: $snapshot['id'], operation: 'unassigned', actorId: $payload['_actor_id'] ?? null);
        }
    }

    /** @param array<string, mixed> $payload */
    public function canAssign(array $payload): bool
    {
        $group = ClassGroup::query()->whereKey($payload['group_id'] ?? null)->where('is_active', true)->first();

        return $group !== null
            && is_string($payload['student_id'] ?? null)
            && StudentEnrollment::query()->where('student_id', $payload['student_id'])->where('class_id', $group->class_id)->where('is_active', true)->exists()
            && $this->memberships->canAssign(groupId: $group->id, studentId: $payload['student_id']);
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $payload */
    public function canReassign(array $snapshot, array $payload): bool
    {
        $group = ClassGroup::query()->whereKey($payload['group_id'] ?? null)->where('is_active', true)->first();

        return $group !== null
            && StudentEnrollment::query()->where('student_id', $snapshot['student_id'])->where('class_id', $group->class_id)->where('is_active', true)->exists()
            && $this->memberships->canReassign(membershipId: $snapshot['id'], groupId: $group->id);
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
