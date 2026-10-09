<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface PromotionProcess
{
    /** @param array<string,mixed> $payload */
    public function fire(string $edge, string $classEnrollmentId, array $payload, string $actorId): string;
}
