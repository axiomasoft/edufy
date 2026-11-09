<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts\AssistedProcess;

interface SchoolAssistedProcessPort
{
    /**
     * Build a package-assisted parent or school internal process view anchored to SchoolOrg native facts.
     *
     * @param  array<string, mixed>  $ownerFacts
     */
    public function buildAssistedProcessView(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        array $ownerFacts,
    ): SchoolAssistedProcessView;

    /**
     * Apply a confirmed Action effect to a SchoolOrg process (e.g. parent meeting RSVP / agenda / report workflow)
     * with status, reconcile, replay, revoke, and lost-commit recovery.
     *
     * @param  array<string, mixed>  $actionPayload
     */
    public function applyConfirmedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $actionId,
        string $operationId,
        string $factRevision,
        string $proposalDigest,
        array $actionPayload,
    ): SchoolAssistedProcessView;

    public function reconcileConfirmedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $actionId,
        string $operationId,
    ): SchoolAssistedProcessView;

    public function revokeConfirmedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $actionId,
        string $operationId,
        string $actorId,
        string $reason,
    ): SchoolAssistedProcessView;
}
