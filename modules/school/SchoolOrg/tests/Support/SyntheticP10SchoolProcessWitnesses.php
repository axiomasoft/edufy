<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use DomainException;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessPort;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessView;

/**
 * SYNTHETIC test witness for P10 (I34, I45) in SchoolOrg:
 * Package-assisted parent and school process proposals, explanations, and confirmed Action downstream effects.
 */
final class SyntheticP10SchoolProcessWitnesses implements SchoolAssistedProcessPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_SCHOOL_ASSISTED_PROCESS_P10_WITNESS';

    /** @var array<string, bool> */
    private array $parentVisibility = [];

    /** @var array<string, array{allowed: bool, confirmable: bool, hold_active: bool, role: string}> */
    private array $staffAuthority = [];

    /** @var array<string, array{digest: string, view: SchoolAssistedProcessView}> */
    private array $actionsByOperation = [];

    /** @var array<string, SchoolAssistedProcessView> */
    private array $actionsByKey = [];

    public function grantParentVisibility(string $schoolId, string $parentId, string $studentId, bool $allowed = true): void
    {
        $this->parentVisibility["{$schoolId}:{$parentId}:{$studentId}"] = $allowed;
    }

    public function grantStaffProcessAuthority(
        string $schoolId,
        string $actorId,
        string $processKind,
        string $role = 'homeroom',
        bool $allowed = true,
        bool $confirmable = true,
        bool $holdActive = false,
    ): void {
        $this->staffAuthority["{$schoolId}:{$actorId}:{$processKind}"] = [
            'allowed' => $allowed,
            'confirmable' => $confirmable,
            'hold_active' => $holdActive,
            'role' => $role,
        ];
    }

    public function seedLostCommitAction(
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
        array $actionPayload = [],
    ): void {
        $view = new SchoolAssistedProcessView(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $audience,
            actorId: $actorId,
            studentId: $studentId,
            operationId: $operationId,
            factRevision: $factRevision,
            status: 'effect_applied',
            confirmable: true,
            dataMinimized: true,
            minimizedFields: array_values(array_map('strval', array_keys($actionPayload))),
            ownerFacts: $actionPayload,
            proposalPayload: ['proposal_digest' => $proposalDigest, 'action' => $actionPayload],
            ownerEffectRef: "org-effect:{$processKind}:{$processId}:{$actionId}",
            replayed: false,
            recoveredFromLostCommit: true,
            metadata: ['witness' => self::WITNESS_KIND],
        );
        $this->actionsByOperation[$operationId] = ['digest' => $proposalDigest, 'view' => $view];
        $this->actionsByKey["{$schoolId}:{$processKind}:{$processId}:{$actionId}"] = $view;
    }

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
    ): SchoolAssistedProcessView {
        if ($audience === 'parent') {
            $allowed = $this->parentVisibility["{$schoolId}:{$actorId}:{$studentId}"] ?? false;
            if (! $allowed) {
                return new SchoolAssistedProcessView(
                    schoolId: $schoolId,
                    processId: $processId,
                    processKind: $processKind,
                    audience: $audience,
                    actorId: $actorId,
                    studentId: $studentId,
                    operationId: $operationId,
                    factRevision: $factRevision,
                    status: 'denied',
                    confirmable: false,
                    dataMinimized: true,
                    reason: 'parent_visibility_revoked_or_missing',
                    metadata: ['witness' => self::WITNESS_KIND],
                );
            }
            $confirmable = true;
        } else {
            $grant = $this->staffAuthority["{$schoolId}:{$actorId}:{$processKind}"] ?? null;
            if ($grant === null || ! $grant['allowed']) {
                return new SchoolAssistedProcessView(
                    schoolId: $schoolId,
                    processId: $processId,
                    processKind: $processKind,
                    audience: $audience,
                    actorId: $actorId,
                    studentId: $studentId,
                    operationId: $operationId,
                    factRevision: $factRevision,
                    status: 'denied',
                    confirmable: false,
                    dataMinimized: true,
                    reason: 'staff_process_authority_denied',
                    metadata: ['witness' => self::WITNESS_KIND],
                );
            }
            $confirmable = $grant['confirmable'] && ! $grant['hold_active'];
        }

        return new SchoolAssistedProcessView(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $audience,
            actorId: $actorId,
            studentId: $studentId,
            operationId: $operationId,
            factRevision: $factRevision,
            status: 'ready',
            confirmable: $confirmable,
            dataMinimized: true,
            minimizedFields: array_values(array_map('strval', array_keys($ownerFacts))),
            ownerFacts: $ownerFacts,
            proposalPayload: [
                'process_id' => $processId,
                'process_kind' => $processKind,
                'fact_revision' => $factRevision,
                'confirmable' => $confirmable,
            ],
            metadata: ['witness' => self::WITNESS_KIND],
        );
    }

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
    ): SchoolAssistedProcessView {
        if (isset($this->actionsByOperation[$operationId])) {
            $existing = $this->actionsByOperation[$operationId];
            if ($existing['digest'] !== $proposalDigest) {
                throw new DomainException('SCHOOL_PROCESS_OPERATION_DIGEST_MISMATCH');
            }
            $prev = $existing['view'];

            return new SchoolAssistedProcessView(
                schoolId: $prev->schoolId,
                processId: $prev->processId,
                processKind: $prev->processKind,
                audience: $prev->audience,
                actorId: $prev->actorId,
                studentId: $prev->studentId,
                operationId: $prev->operationId,
                factRevision: $prev->factRevision,
                status: $prev->status,
                confirmable: $prev->confirmable,
                dataMinimized: $prev->dataMinimized,
                minimizedFields: $prev->minimizedFields,
                strippedFields: $prev->strippedFields,
                ownerFacts: $prev->ownerFacts,
                proposalPayload: $prev->proposalPayload,
                ownerEffectRef: $prev->ownerEffectRef,
                reason: $prev->reason,
                replayed: true,
                recoveredFromLostCommit: $prev->recoveredFromLostCommit,
                metadata: $prev->metadata,
            );
        }

        if ($audience === 'parent') {
            if (! ($this->parentVisibility["{$schoolId}:{$actorId}:{$studentId}"] ?? false)) {
                throw new DomainException('PARENT_PROCESS_ACTION_VISIBILITY_REVOKED');
            }
        } else {
            $grant = $this->staffAuthority["{$schoolId}:{$actorId}:{$processKind}"] ?? null;
            if ($grant === null || ! $grant['allowed'] || ! $grant['confirmable'] || $grant['hold_active']) {
                throw new DomainException('SCHOOL_PROCESS_ACTION_NOT_CONFIRMABLE');
            }
        }

        $view = new SchoolAssistedProcessView(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $audience,
            actorId: $actorId,
            studentId: $studentId,
            operationId: $operationId,
            factRevision: $factRevision,
            status: 'effect_applied',
            confirmable: true,
            dataMinimized: true,
            minimizedFields: array_values(array_map('strval', array_keys($actionPayload))),
            ownerFacts: $actionPayload,
            proposalPayload: [
                'action_id' => $actionId,
                'proposal_digest' => $proposalDigest,
                'applied_payload' => $actionPayload,
            ],
            ownerEffectRef: "org-effect:{$processKind}:{$processId}:{$actionId}",
            replayed: false,
            recoveredFromLostCommit: false,
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->actionsByOperation[$operationId] = ['digest' => $proposalDigest, 'view' => $view];
        $this->actionsByKey["{$schoolId}:{$processKind}:{$processId}:{$actionId}"] = $view;

        return $view;
    }

    public function reconcileConfirmedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $actionId,
        string $operationId,
    ): SchoolAssistedProcessView {
        if (isset($this->actionsByOperation[$operationId])) {
            return $this->actionsByOperation[$operationId]['view'];
        }
        $key = "{$schoolId}:{$processKind}:{$processId}:{$actionId}";
        if (isset($this->actionsByKey[$key])) {
            return $this->actionsByKey[$key];
        }

        return new SchoolAssistedProcessView(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: 'school_staff',
            actorId: 'unknown',
            studentId: null,
            operationId: $operationId,
            factRevision: 'unknown',
            status: 'not_applied',
            confirmable: false,
            dataMinimized: true,
            reason: 'process_action_not_found',
            metadata: ['witness' => self::WITNESS_KIND],
        );
    }

    public function revokeConfirmedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $actionId,
        string $operationId,
        string $actorId,
        string $reason,
    ): SchoolAssistedProcessView {
        $key = "{$schoolId}:{$processKind}:{$processId}:{$actionId}";
        $existing = $this->actionsByKey[$key] ?? null;

        $revoked = new SchoolAssistedProcessView(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $existing?->audience ?? 'school_staff',
            actorId: $actorId,
            studentId: $existing?->studentId,
            operationId: $operationId,
            factRevision: $existing?->factRevision ?? 'revoked',
            status: 'effect_revoked',
            confirmable: false,
            dataMinimized: true,
            ownerEffectRef: $existing?->ownerEffectRef,
            reason: $reason,
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->actionsByKey[$key] = $revoked;
        $this->actionsByOperation[$operationId] = ['digest' => 'revoked', 'view' => $revoked];

        return $revoked;
    }
}
