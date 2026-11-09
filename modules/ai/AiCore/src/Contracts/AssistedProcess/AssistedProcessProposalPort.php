<?php

declare(strict_types=1);

namespace AiCore\Contracts\AssistedProcess;

interface AssistedProcessProposalPort
{
    /**
     * Build a package-assisted parent or school process proposal/explanation preserving native owner facts,
     * current permissions, and strict data minimization (I45).
     *
     * @param  array<string, mixed>  $nativeFacts
     */
    public function composeAssistedProcessView(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        array $nativeFacts,
    ): AssistedProcessViewReceipt;

    /**
     * Confirm an assisted process action and hand off to the owning process contour when confirmable.
     *
     * @param  array<string, mixed>  $actionPayload
     */
    public function confirmAssistedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        string $proposalDigest,
        array $actionPayload,
    ): AssistedProcessViewReceipt;
}
