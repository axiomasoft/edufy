<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface ClassGroupMembershipProcess
{
    /** @param array<string, mixed> $payload */
    public function assign(array $payload, string $actorId): string;

    /** @param array<string, mixed> $payload */
    public function reassign(string $membershipId, array $payload, string $actorId): string;

    /** @param array<string, mixed> $payload */
    public function unassign(string $membershipId, array $payload, string $actorId): string;

    public function unassignForClassTransfer(string $studentId, string $classId, string $leftAt): void;
}
