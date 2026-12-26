<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Audience-bound Student BFF relay port for package-assisted parent and school process
 * proposals, explanations, confirmed actions, status reconciliation, and revocations (P10 / I34, I45).
 */
interface StudentAssistedProcessRelayPort
{
    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function readAssistedProcessView(
        StudentActorProof $proof,
        string $processId,
        string $schoolId,
        string $processKind,
        string $audience,
        ?string $studentId = null,
        ?string $factRevision = null,
    ): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: array<string, mixed>}
     */
    public function confirmAssistedProcessAction(
        StudentActorProof $proof,
        string $processId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reconcileAssistedProcessAction(
        StudentActorProof $proof,
        string $processId,
        string $operationId,
    ): array;
}
