<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface LeaveProcess
{
    /** @param array<string, mixed> $payload */
    public function grant(string $enrollmentId, array $payload, string $actorId): string;

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $subjectId, array $payload, string $actorId): string;
}
