<?php

declare(strict_types=1);

namespace Clubs\Contracts;

interface ClubMembershipService
{
    public function request(string $clubId, string $studentId, string $createdBy): string;

    public function activate(string $membershipId, string $actorId): void;

    public function reject(string $membershipId, string $actorId, ?string $reason = null): void;

    public function withdraw(string $membershipId, string $actorId): void;

    public function leave(string $membershipId, string $actorId): void;

    public function remove(string $membershipId, string $actorId, ?string $reason = null): void;

    public function recordParentApproval(string $membershipId, string $parentId): void;

    public function closeByProcess(string $studentId, string $schoolId, string $eventName): int;
}
