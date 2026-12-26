<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Audience-bound Student BFF relay port for end-to-end text learning journey turns,
 * transcript history, turn status reconciliation, and runtime continuation (I32, I33).
 */
interface StudentTextJourneyRelayPort
{
    /**
     * @param  array{
     *     school_id: string,
     *     selection_revision: string,
     *     turn_sequence: int,
     *     message_text: string,
     *     expected_context_revision: int
     * }  $payload
     * @return array{status: int, body: array<string, mixed>}
     */
    public function submitTurn(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function readTurnHistory(
        StudentActorProof $proof,
        string $sessionId,
        ?int $afterTurn = null,
        ?string $selectionRevision = null,
    ): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function readTurnStatus(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
    ): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function continueRuntimeSession(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
        int $expectedTurnSequence,
    ): array;
}
