<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Audience-bound Student BFF relay port to owning AiCore/School/Content session and continuation operations.
 * Implementations must never fabricate model output, mastery, or business SQL state in the BFF.
 */
interface StudentWorkspaceRelayPort
{
    /**
     * @param  array{school_id?: ?string, topic_id?: ?string, module_id?: ?string}  $selectors
     * @return array{status: int, body: array<string, mixed>}
     */
    public function readContext(StudentActorProof $proof, array $selectors): array;

    /**
     * @param  array{school_id?: ?string, topic_id?: ?string, cursor?: ?string, selection_revision?: ?string}  $query
     * @return array{status: int, body: array<string, mixed>}
     */
    public function discoverSessions(StudentActorProof $proof, array $query): array;

    /**
     * @param  array{school_id: string, topic_id: string, module_id: ?string, selection_revision: string, context: LearningContextPayload}  $payload
     * @return array{status: int, body: array<string, mixed>}
     */
    public function startSession(StudentActorProof $proof, string $operationId, array $payload, string $bodyDigest): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function readSession(StudentActorProof $proof, string $sessionId, ?string $selectionRevision): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function updateContext(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        int $expectedRevision,
        string $selectionRevision,
        LearningContextPayload $context,
        string $bodyDigest,
    ): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reconcile(StudentActorProof $proof, ?string $sessionId, ?string $operationId): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function continueTerminalSession(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
    ): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function requestHandoff(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
        string $problemSummary,
        string $bodyDigest,
    ): array;

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function readHandoffStatus(StudentActorProof $proof, string $sessionId, string $operationId): array;
}
