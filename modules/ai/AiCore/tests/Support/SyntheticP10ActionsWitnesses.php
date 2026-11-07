<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Contracts\Actions\ConfirmedActionEffectPort;
use AiCore\Contracts\Actions\ConfirmedActionEffectReceipt;
use AiCore\Contracts\AssistedProcess\AssistedProcessProposalPort;
use AiCore\Contracts\AssistedProcess\AssistedProcessViewReceipt;
use DomainException;

/**
 * SYNTHETIC test witness for P10 (I34, I45):
 * Confirmed Actions downstream effects, H07 homework decision separation, and package-assisted parent/school views.
 */
final class SyntheticP10ActionsWitnesses implements
    AssistedProcessProposalPort,
    ConfirmedActionEffectPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_ACTIONS_ASSISTED_PROCESS_P10_WITNESS';

    /** @var array<string, array{digest: string, receipt: ConfirmedActionEffectReceipt}> */
    private array $effectsByOperation = [];

    /** @var array<string, ConfirmedActionEffectReceipt> */
    private array $effectsByActionKey = [];

    /** @var array<string, AssistedProcessViewReceipt> */
    private array $processViewsByOperation = [];

    /** @var array<string, array{digest: string, receipt: AssistedProcessViewReceipt}> */
    private array $confirmedProcessActions = [];

    /** @var array<string, bool> */
    private array $guardianVisibility = [];

    /** @var array<string, bool> */
    private array $studentConsent = [];

    /** @var array<string, array{allowed: bool, confirmable: bool, hold_active: bool}> */
    private array $schoolProcessAuthority = [];

    public function grantGuardianAccess(string $schoolId, string $parentId, string $studentId, bool $visible = true, bool $consent = true): void
    {
        $this->guardianVisibility["{$schoolId}:{$parentId}:{$studentId}"] = $visible;
        $this->studentConsent["{$schoolId}:{$studentId}"] = $consent;
    }

    public function grantSchoolProcessActor(
        string $schoolId,
        string $actorId,
        string $processKind,
        bool $allowed = true,
        bool $confirmable = true,
        bool $holdActive = false,
    ): void {
        $this->schoolProcessAuthority["{$schoolId}:{$actorId}:{$processKind}"] = [
            'allowed' => $allowed,
            'confirmable' => $confirmable,
            'hold_active' => $holdActive,
        ];
    }

    public function seedLostCommitEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
        string $actorId,
        string $proposalDigest,
        array $ownerPayload = [],
    ): void {
        $receipt = new ConfirmedActionEffectReceipt(
            schoolId: $schoolId,
            actionId: $actionId,
            taskId: $taskId,
            operationId: $operationId,
            ownerContour: $ownerContour,
            targetObjectId: $targetObjectId,
            actorId: $actorId,
            proposalDigest: $proposalDigest,
            effectStatus: 'applied',
            officialGradeInferred: false,
            replayed: false,
            recoveredFromLostCommit: true,
            ownerReceiptRef: "owner-rcpt:{$ownerContour}:{$targetObjectId}:{$operationId}",
            ownerEffectPayload: $ownerPayload,
            metadata: ['witness' => self::WITNESS_KIND],
        );
        $this->effectsByActionKey[$this->actionKey($schoolId, $actionId, $ownerContour, $targetObjectId)] = $receipt;
        $this->effectsByOperation[$operationId] = ['digest' => $proposalDigest, 'receipt' => $receipt];
    }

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
    ): ConfirmedActionEffectReceipt {
        if (isset($this->effectsByOperation[$operationId])) {
            $existing = $this->effectsByOperation[$operationId];
            if ($existing['digest'] !== $proposalDigest) {
                throw new DomainException('CONFIRMED_ACTION_OPERATION_DIGEST_MISMATCH');
            }
            $prev = $existing['receipt'];

            return new ConfirmedActionEffectReceipt(
                schoolId: $prev->schoolId,
                actionId: $prev->actionId,
                taskId: $prev->taskId,
                operationId: $prev->operationId,
                ownerContour: $prev->ownerContour,
                targetObjectId: $prev->targetObjectId,
                actorId: $prev->actorId,
                proposalDigest: $prev->proposalDigest,
                effectStatus: $prev->effectStatus,
                officialGradeInferred: false,
                replayed: true,
                recoveredFromLostCommit: $prev->recoveredFromLostCommit,
                ownerReceiptRef: $prev->ownerReceiptRef,
                reason: $prev->reason,
                ownerEffectPayload: $prev->ownerEffectPayload,
                metadata: $prev->metadata,
            );
        }

        $actionKey = $this->actionKey($schoolId, $actionId, $ownerContour, $targetObjectId);
        if (isset($this->effectsByActionKey[$actionKey]) && $this->effectsByActionKey[$actionKey]->effectStatus === 'revoked') {
            throw new DomainException('CONFIRMED_ACTION_ALREADY_REVOKED');
        }

        // H07: Homework action confirmation records only diagnostic/artifact confirmation, never an official mark
        $effectPayload = $confirmedPayload;
        if ($ownerContour === 'journal.homework') {
            unset($effectPayload['official_mark_id'], $effectPayload['official_mark_value']);
            $effectPayload['artifact_status'] = 'homework_ai_artifact_confirmed';
            $effectPayload['requires_distinct_teacher_decision_h07'] = true;
        }

        $receipt = new ConfirmedActionEffectReceipt(
            schoolId: $schoolId,
            actionId: $actionId,
            taskId: $taskId,
            operationId: $operationId,
            ownerContour: $ownerContour,
            targetObjectId: $targetObjectId,
            actorId: $actorId,
            proposalDigest: $proposalDigest,
            effectStatus: 'applied',
            officialGradeInferred: false,
            replayed: false,
            recoveredFromLostCommit: false,
            ownerReceiptRef: "owner-rcpt:{$ownerContour}:{$targetObjectId}:{$operationId}",
            ownerEffectPayload: $effectPayload,
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->effectsByOperation[$operationId] = ['digest' => $proposalDigest, 'receipt' => $receipt];
        $this->effectsByActionKey[$actionKey] = $receipt;

        return $receipt;
    }

    public function reconcileConfirmedActionEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
    ): ConfirmedActionEffectReceipt {
        if (isset($this->effectsByOperation[$operationId])) {
            return $this->effectsByOperation[$operationId]['receipt'];
        }

        $actionKey = $this->actionKey($schoolId, $actionId, $ownerContour, $targetObjectId);
        if (isset($this->effectsByActionKey[$actionKey])) {
            return $this->effectsByActionKey[$actionKey];
        }

        return new ConfirmedActionEffectReceipt(
            schoolId: $schoolId,
            actionId: $actionId,
            taskId: $taskId,
            operationId: $operationId,
            ownerContour: $ownerContour,
            targetObjectId: $targetObjectId,
            actorId: 'unknown',
            proposalDigest: 'none',
            effectStatus: 'not_applied',
            officialGradeInferred: false,
            replayed: false,
            recoveredFromLostCommit: false,
            reason: 'owner_effect_not_found',
            metadata: ['witness' => self::WITNESS_KIND],
        );
    }

    public function revokeConfirmedActionEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
        string $actorId,
        string $reason,
    ): ConfirmedActionEffectReceipt {
        $actionKey = $this->actionKey($schoolId, $actionId, $ownerContour, $targetObjectId);
        $existing = $this->effectsByActionKey[$actionKey] ?? null;

        $revoked = new ConfirmedActionEffectReceipt(
            schoolId: $schoolId,
            actionId: $actionId,
            taskId: $taskId,
            operationId: $operationId,
            ownerContour: $ownerContour,
            targetObjectId: $targetObjectId,
            actorId: $actorId,
            proposalDigest: $existing?->proposalDigest ?? 'revoked-before-apply',
            effectStatus: 'revoked',
            officialGradeInferred: false,
            replayed: false,
            recoveredFromLostCommit: false,
            ownerReceiptRef: $existing?->ownerReceiptRef,
            reason: $reason,
            ownerEffectPayload: ['revoked_reason' => $reason],
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->effectsByActionKey[$actionKey] = $revoked;
        $this->effectsByOperation[$operationId] = ['digest' => $revoked->proposalDigest, 'receipt' => $revoked];

        return $revoked;
    }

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
    ): AssistedProcessViewReceipt {
        if ($audience === 'parent') {
            $visKey = "{$schoolId}:{$actorId}:{$studentId}";
            $consentKey = "{$schoolId}:{$studentId}";
            if (! ($this->guardianVisibility[$visKey] ?? false)) {
                return new AssistedProcessViewReceipt(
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
                    reason: 'guardian_visibility_revoked_or_missing',
                    metadata: ['witness' => self::WITNESS_KIND],
                );
            }
            if (! ($this->studentConsent[$consentKey] ?? false)) {
                return new AssistedProcessViewReceipt(
                    schoolId: $schoolId,
                    processId: $processId,
                    processKind: $processKind,
                    audience: $audience,
                    actorId: $actorId,
                    studentId: $studentId,
                    operationId: $operationId,
                    factRevision: $factRevision,
                    status: 'consent_revoked',
                    confirmable: false,
                    dataMinimized: true,
                    reason: 'personal_data_consent_required',
                    metadata: ['witness' => self::WITNESS_KIND],
                );
            }
        }

        if ($audience === 'school_staff') {
            $grant = $this->schoolProcessAuthority["{$schoolId}:{$actorId}:{$processKind}"] ?? null;
            if ($grant === null || ! $grant['allowed']) {
                return new AssistedProcessViewReceipt(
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
                    reason: 'school_process_authority_denied',
                    metadata: ['witness' => self::WITNESS_KIND],
                );
            }
            $confirmable = $grant['confirmable'] && ! $grant['hold_active'];
        } else {
            $confirmable = true;
        }

        $minimizedFields = array_values(array_map('strval', array_keys($nativeFacts)));
        $receipt = new AssistedProcessViewReceipt(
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
            minimizedFields: $minimizedFields,
            strippedSensitiveFields: [],
            proposalPayload: [
                'process_kind' => $processKind,
                'fact_revision' => $factRevision,
                'facts' => $nativeFacts,
                'suggested_next_step' => "action:{$processKind}:{$factRevision}",
            ],
            explanationText: "Пакетное объяснение процесса [{$processKind}] по ревизии фактов {$factRevision}.",
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->processViewsByOperation[$operationId] = $receipt;

        return $receipt;
    }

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
    ): AssistedProcessViewReceipt {
        if (isset($this->confirmedProcessActions[$operationId])) {
            $existing = $this->confirmedProcessActions[$operationId];
            if ($existing['digest'] !== $proposalDigest) {
                throw new DomainException('ASSISTED_PROCESS_OPERATION_DIGEST_MISMATCH');
            }
            $prev = $existing['receipt'];

            return new AssistedProcessViewReceipt(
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
                strippedSensitiveFields: $prev->strippedSensitiveFields,
                proposalPayload: $prev->proposalPayload,
                explanationText: $prev->explanationText,
                reason: $prev->reason,
                replayed: true,
                metadata: $prev->metadata,
            );
        }

        if ($audience === 'parent') {
            $visKey = "{$schoolId}:{$actorId}:{$studentId}";
            $consentKey = "{$schoolId}:{$studentId}";
            if (! ($this->guardianVisibility[$visKey] ?? false) || ! ($this->studentConsent[$consentKey] ?? false)) {
                throw new DomainException('PARENT_ASSISTED_ACTION_AUTHORITY_OR_CONSENT_REVOKED');
            }
        }

        if ($audience === 'school_staff') {
            $grant = $this->schoolProcessAuthority["{$schoolId}:{$actorId}:{$processKind}"] ?? null;
            if ($grant === null || ! $grant['allowed'] || ! $grant['confirmable'] || $grant['hold_active']) {
                throw new DomainException('SCHOOL_ASSISTED_ACTION_NONCONFIRMABLE_OR_HELD');
            }
        }

        $receipt = new AssistedProcessViewReceipt(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $audience,
            actorId: $actorId,
            studentId: $studentId,
            operationId: $operationId,
            factRevision: $factRevision,
            status: 'action_confirmed',
            confirmable: true,
            dataMinimized: true,
            minimizedFields: array_values(array_map('strval', array_keys($actionPayload))),
            proposalPayload: [
                'proposal_digest' => $proposalDigest,
                'confirmed_action' => $actionPayload,
            ],
            explanationText: "Подтверждено действие процесса [{$processKind}] по ревизии {$factRevision}.",
            replayed: false,
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->confirmedProcessActions[$operationId] = ['digest' => $proposalDigest, 'receipt' => $receipt];

        return $receipt;
    }

    private function actionKey(string $schoolId, string $actionId, string $ownerContour, string $targetObjectId): string
    {
        return "{$schoolId}:{$ownerContour}:{$targetObjectId}:{$actionId}";
    }
}
