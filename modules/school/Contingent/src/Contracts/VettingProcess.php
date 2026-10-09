<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface VettingProcess
{
    /** @param array<string, mixed> $payload */
    public function submit(array $payload, string $actorId): string;

    /** @param array<string, mixed> $payload */
    public function fastTrack(array $payload, string $actorId): string;

    /** Start the synchronous prescreen and apply its terminal synchronous verdict. */
    public function startPrescreen(string $verificationId): string;

    /** @param array<string, mixed> $resolution */
    public function applyModerationResolution(string $verificationId, array $resolution): string;

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $verificationId, array $payload, ?string $actorId): string;
}
