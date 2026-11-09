<?php

declare(strict_types=1);

namespace AiCore\Contracts\Actions;

interface ConfirmedActionEffectPort
{
    /**
     * Apply a confirmed native AI action proposal to its owning domain contour outside any SQL transaction.
     * Single action confirmation never infers or writes an official Journal grade (H07).
     *
     * @param  array<string, mixed>  $confirmedPayload
     */
    public function applyConfirmedActionEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
        string $actorId,
        string $proposalDigest,
        array $confirmedPayload,
    ): ConfirmedActionEffectReceipt;

    /**
     * Read current downstream effect status or reconcile a lost commit receipt.
     */
    public function reconcileConfirmedActionEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
    ): ConfirmedActionEffectReceipt;

    /**
     * Revoke a confirmed action downstream effect without mutating historical ai_tasks.output.
     */
    public function revokeConfirmedActionEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
        string $actorId,
        string $reason,
    ): ConfirmedActionEffectReceipt;
}
