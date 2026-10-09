<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Policies;

use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use Contingent\Application\Ports\Identity\SchoolMembershipReader;
use Illuminate\Support\Str;

final readonly class CanManageSchoolTransition
{
    public function __construct(private SchoolMembershipReader $memberships, private ParentRelationshipReader $parentLinks) {}

    /** @param array<string, mixed> $payload */
    public function request(?string $actorId, array $payload): bool
    {
        if ($actorId === null || ! Str::isUuid($actorId)) {
            return false;
        }
        if ($this->isStaff(actorId: $actorId, schoolId: $payload['school_id'] ?? null)) {
            return true;
        }

        return is_string($payload['student_id'] ?? null)
            && is_string($payload['school_id'] ?? null)
            && $this->memberships->inSchool(userId: $actorId, schoolId: $payload['school_id'])->parent
            && $this->parentLinks->linksParentToStudent(parentId: $actorId, studentId: $payload['student_id']);
    }

    /** @param array<string, mixed> $snapshot */
    public function staff(?string $actorId, array $snapshot): bool
    {
        return $actorId !== null && $this->isStaff(actorId: $actorId, schoolId: $snapshot['school_id'] ?? null);
    }

    /** @param array<string, mixed> $snapshot */
    public function cancel(?string $actorId, array $snapshot): bool
    {
        return $actorId !== null && ($actorId === ($snapshot['initiated_by'] ?? null) || $this->isStaff(actorId: $actorId, schoolId: $snapshot['school_id'] ?? null));
    }

    private function isStaff(string $actorId, mixed $schoolId): bool
    {
        return is_string($schoolId) && array_intersect(['admin', 'secretary'], $this->memberships->inSchool(userId: $actorId, schoolId: $schoolId)->positions) !== [];
    }
}
