<?php

declare(strict_types=1);

namespace Government\Contracts;

interface MinistryVettingProcess
{
    /** @param array<string, mixed> $payload */
    public function submit(array $payload, string $actorId): string;

    public function startPrescreen(string $verificationId): string;

    /**
     * Trusted system callback, never raw user input.
     *
     * @param  array<string, mixed>  $resolution
     */
    public function applyModerationResolution(string $verificationId, array $resolution): string;

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $verificationId, array $payload, string $actorId): string;

    public function expire(string $membershipId): string;
}
