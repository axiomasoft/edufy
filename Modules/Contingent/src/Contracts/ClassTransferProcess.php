<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface ClassTransferProcess
{
    /**
     * Assign the first class inside an already active school episode.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assignClass(array $payload, string $actorId): string;

    /** @param array<string, mixed> $payload */
    public function request(array $payload, string $actorId): string;

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $transferId, array $payload, string $actorId): string;
}
