<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ClassGroupMembershipWriter
{
    public function assign(string $groupId, string $studentId, string $joinedAt): string;

    public function unassign(string $membershipId, string $leftAt): void;

    public function reassign(string $membershipId, string $groupId, string $leftAt, string $joinedAt): string;

    public function canAssign(string $groupId, string $studentId): bool;

    public function canReassign(string $membershipId, string $groupId): bool;

    /** @return list<string> */
    public function activeMembershipIds(string $studentId, string $classId): array;
}
