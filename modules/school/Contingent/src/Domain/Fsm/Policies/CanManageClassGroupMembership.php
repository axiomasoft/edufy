<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Policies;

use Contingent\Application\Ports\Identity\SchoolMembershipReader;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;

final readonly class CanManageClassGroupMembership
{
    public function __construct(private SchoolMembershipReader $memberships) {}

    /** @param array<string, mixed> $payload */
    public function assign(?string $actorId, array $payload): bool
    {
        return $actorId !== null && is_string($payload['group_id'] ?? null) && $this->canManageGroup(actorId: $actorId, groupId: $payload['group_id']);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function reassign(?string $actorId, array $snapshot, array $payload): bool
    {
        return $actorId !== null
            && (is_string($snapshot['group_id'] ?? null) && $this->canManageGroup(actorId: $actorId, groupId: $snapshot['group_id'])
                || is_string($payload['group_id'] ?? null) && $this->canManageGroup(actorId: $actorId, groupId: $payload['group_id']));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function unassign(?string $actorId, array $snapshot, array $payload): bool
    {
        if ($actorId === null) {
            return ($payload['_system_class_transfer'] ?? false) === true;
        }

        return is_string($snapshot['group_id'] ?? null) && $this->canManageGroup(actorId: $actorId, groupId: $snapshot['group_id']);
    }

    private function canManageGroup(string $actorId, string $groupId): bool
    {
        $group = ClassGroup::query()->whereKey($groupId)->first();
        if ($group === null) {
            return false;
        }

        if (array_intersect(['admin', 'secretary'], $this->memberships->inSchool(userId: $actorId, schoolId: $group->school_id)->positions) !== []) {
            return true;
        }

        return ClassSubject::query()->where('group_id', $group->id)->where('teacher_id', $actorId)->exists();
    }
}
