<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface ExpulsionProcess
{
    /** @param array<string, mixed> $payload */
    public function request(array $payload, string $actorId): string;

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $expulsionId, array $payload, string $actorId): string;
}
