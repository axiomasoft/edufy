<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface EducationFormProcess
{
    /** @param array<string,mixed> $payload */
    public function fire(string $edge, string $enrollmentId, array $payload, string $actorId): string;
}
