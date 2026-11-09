<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Audience-bound Student BFF relay port for live Loqum voice continuity, playout/interrupt
 * testimony, consent/source revoke, and conservative transcript projection (I42 / H11).
 */
interface StudentVoiceContinuityRelayPort
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: array<string, mixed>}
     */
    public function submitVoiceUtterance(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reportPlayoutOrInterrupt(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: array<string, mixed>}
     */
    public function revokeVoiceContinuity(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function readVoiceTranscriptProjection(
        StudentActorProof $proof,
        string $sessionId,
    ): array;
}
