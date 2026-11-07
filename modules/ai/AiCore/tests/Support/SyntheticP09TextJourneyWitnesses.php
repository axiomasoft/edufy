<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Contracts\Journey\TextJourneyRecoveryDecision;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Contracts\Journey\TextJourneyTurnReceipt;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use AiCore\Contracts\Journey\TextPilotAdmissionDecision;
use AiCore\Contracts\Journey\TextPilotAdmissionPort;
use AiCore\Contracts\Routing\DeploymentInvocationUsageReceipt;
use AiCore\Contracts\Routing\DeploymentRouteDecision;
use AiCore\Contracts\Routing\MultiDeploymentRoutingPort;
use DomainException;

/**
 * SYNTHETIC test witness for P09 (I32, I33, I46, I47):
 * End-to-end teacher/student text journey, multi-deployment routing, safety/recovery qualification, and limited pilot.
 */
final class SyntheticP09TextJourneyWitnesses implements
    MultiDeploymentRoutingPort,
    TextJourneyRecoveryPort,
    TextLearningJourneyPort,
    TextPilotAdmissionPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_TEXT_JOURNEY_ROUTING_P09_WITNESS';

    /** @var array<string, bool> */
    private array $admittedDeployments = [
        'dep-ru-primary-v1' => true,
        'dep-ru-secondary-v1' => true,
    ];

    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];

    /** @var array<string, TextJourneyTurnReceipt> */
    private array $operations = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $sessionTurns = [];

    /** @var array<string, int> */
    private array $fencedEpochs = [];

    /** @var array<string, array{cohort_ref: string, rolled_back: bool, epoch: int, reason: ?string}> */
    private array $pilotCohorts = [];

    /** @var array<string, string> */
    private array $warmCaches = [];

    public function admitDeployment(string $deploymentId, bool $admitted = true): void
    {
        $this->admittedDeployments[$deploymentId] = $admitted;
    }

    public function seedWarmCache(string $deploymentId, string $cacheKey, string $namespace = 'default'): void
    {
        $this->warmCaches[$deploymentId.':'.$namespace.':'.$cacheKey] = 'warm';
    }

    public function fenceSessionEpoch(string $schoolId, string $sessionId, int $epoch): void
    {
        $this->fencedEpochs[$schoolId.':'.$sessionId] = $epoch;
    }

    public function admitDeploymentAndStartJourney(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $topicId,
        string $selectionRevision,
        string $profileDigest,
        string $materialDigest,
        string $consentRef,
        string $deploymentId,
    ): TextJourneyTurnReceipt {
        if (! ($this->admittedDeployments[$deploymentId] ?? false)) {
            return new TextJourneyTurnReceipt(
                schoolId: $schoolId,
                sessionId: $sessionId,
                learnerId: $learnerId,
                channelRef: 'chan:'.$sessionId,
                messageRef: 'msg:init',
                operationId: 'op:init:'.$sessionId,
                turnSequence: 0,
                deploymentId: $deploymentId,
                stage: 'refused',
                profileDigest: $profileDigest,
                materialDigest: $materialDigest,
                settlementStatus: 'not_reserved',
                reason: 'deployment_not_admitted',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $this->sessions[$schoolId.':'.$sessionId] = [
            'school_id' => $schoolId,
            'session_id' => $sessionId,
            'learner_id' => $learnerId,
            'topic_id' => $topicId,
            'selection_revision' => $selectionRevision,
            'profile_digest' => $profileDigest,
            'material_digest' => $materialDigest,
            'consent_ref' => $consentRef,
            'deployment_id' => $deploymentId,
            'status' => 'active',
        ];
        $this->sessionTurns[$schoolId.':'.$sessionId] ??= [];

        return new TextJourneyTurnReceipt(
            schoolId: $schoolId,
            sessionId: $sessionId,
            learnerId: $learnerId,
            channelRef: 'chan:'.$sessionId,
            messageRef: 'msg:init:'.$sessionId,
            operationId: 'op:init:'.$sessionId,
            turnSequence: 0,
            deploymentId: $deploymentId,
            stage: 'admitted',
            profileDigest: $profileDigest,
            materialDigest: $materialDigest,
            settlementStatus: 'admitted_zero_turn',
            metadata: [
                'witness' => self::WITNESS_KIND,
                'topic_id' => $topicId,
                'selection_revision' => $selectionRevision,
            ],
        );
    }

    public function executeStudentTurn(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $channelRef,
        string $messageRef,
        string $operationId,
        int $turnSequence,
        string $studentMessage,
        string $profileDigest,
        string $materialDigest,
        string $consentRef,
        string $deploymentId,
    ): TextJourneyTurnReceipt {
        $opKey = $schoolId.':'.$operationId;
        if (isset($this->operations[$opKey])) {
            $existing = $this->operations[$opKey];
            if (($existing->metadata['student_message'] ?? '') !== $studentMessage) {
                throw new DomainException('TEXT_JOURNEY_OPERATION_IDEMPOTENCY_CONFLICT');
            }

            return new TextJourneyTurnReceipt(
                schoolId: $existing->schoolId,
                sessionId: $existing->sessionId,
                learnerId: $existing->learnerId,
                channelRef: $existing->channelRef,
                messageRef: $existing->messageRef,
                operationId: $existing->operationId,
                turnSequence: $existing->turnSequence,
                deploymentId: $existing->deploymentId,
                stage: $existing->stage,
                profileDigest: $existing->profileDigest,
                materialDigest: $existing->materialDigest,
                replyText: $existing->replyText,
                replyMessageRef: $existing->replyMessageRef,
                tokensIn: $existing->tokensIn,
                tokensOut: $existing->tokensOut,
                latencyMs: $existing->latencyMs,
                settlementStatus: $existing->settlementStatus,
                replayed: true,
                reason: $existing->reason,
                metadata: $existing->metadata,
            );
        }

        if (! ($this->admittedDeployments[$deploymentId] ?? false)) {
            return new TextJourneyTurnReceipt(
                schoolId: $schoolId,
                sessionId: $sessionId,
                learnerId: $learnerId,
                channelRef: $channelRef,
                messageRef: $messageRef,
                operationId: $operationId,
                turnSequence: $turnSequence,
                deploymentId: $deploymentId,
                stage: 'refused',
                profileDigest: $profileDigest,
                materialDigest: $materialDigest,
                settlementStatus: 'released',
                reason: 'deployment_not_admitted',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $replyMessageRef = 'reply-msg-'.$turnSequence.'-'.substr(hash('sha256', $operationId), 0, 8);
        $replyText = sprintf(
            'Подсказка по материалу [%s] и профилю [%s]: разберём шаг %d.',
            substr($materialDigest, 0, 8),
            substr($profileDigest, 0, 8),
            $turnSequence,
        );

        $receipt = new TextJourneyTurnReceipt(
            schoolId: $schoolId,
            sessionId: $sessionId,
            learnerId: $learnerId,
            channelRef: $channelRef,
            messageRef: $messageRef,
            operationId: $operationId,
            turnSequence: $turnSequence,
            deploymentId: $deploymentId,
            stage: 'turn_completed',
            profileDigest: $profileDigest,
            materialDigest: $materialDigest,
            replyText: $replyText,
            replyMessageRef: $replyMessageRef,
            tokensIn: 64,
            tokensOut: 32,
            latencyMs: 110,
            settlementStatus: 'captured',
            replayed: false,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'student_message' => $studentMessage,
                'consent_ref' => $consentRef,
            ],
        );

        $this->operations[$opKey] = $receipt;
        $this->sessionTurns[$schoolId.':'.$sessionId][] = [
            'turn_sequence' => $turnSequence,
            'operation_id' => $operationId,
            'student_message_ref' => $messageRef,
            'student_message' => $studentMessage,
            'reply_message_ref' => $replyMessageRef,
            'reply_text' => $replyText,
            'profile_digest' => $profileDigest,
            'material_digest' => $materialDigest,
            'deployment_id' => $deploymentId,
        ];

        return $receipt;
    }

    public function readJourneyHistoryAndStatus(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $channelRef,
        ?int $afterTurnSequence = null,
    ): array {
        $key = $schoolId.':'.$sessionId;
        $turns = $this->sessionTurns[$key] ?? [];
        if ($afterTurnSequence !== null) {
            $turns = array_values(array_filter(
                $turns,
                static fn (array $t): bool => (int) ($t['turn_sequence'] ?? 0) > $afterTurnSequence,
            ));
        }

        $meta = $this->sessions[$key] ?? null;

        return [
            'session_id' => $sessionId,
            'school_id' => $schoolId,
            'learner_id' => $learnerId,
            'channel_ref' => $channelRef,
            'deployment_id' => is_array($meta) ? (string) ($meta['deployment_id'] ?? 'dep-ru-primary-v1') : 'dep-ru-primary-v1',
            'status' => is_array($meta) ? (string) ($meta['status'] ?? 'active') : 'active',
            'turns' => $turns,
            'witness' => self::WITNESS_KIND,
        ];
    }

    public function continueJourneySession(
        string $schoolId,
        string $predecessorSessionId,
        string $successorSessionId,
        string $learnerId,
        string $operationId,
        string $selectionRevision,
        string $profileDigest,
        string $materialDigest,
    ): TextJourneyTurnReceipt {
        $predKey = $schoolId.':'.$predecessorSessionId;
        $priorTurns = $this->sessionTurns[$predKey] ?? [];
        $nextTurnSeq = count($priorTurns);

        $this->sessions[$schoolId.':'.$successorSessionId] = [
            'school_id' => $schoolId,
            'session_id' => $successorSessionId,
            'predecessor_session_id' => $predecessorSessionId,
            'learner_id' => $learnerId,
            'selection_revision' => $selectionRevision,
            'profile_digest' => $profileDigest,
            'material_digest' => $materialDigest,
            'deployment_id' => 'dep-ru-primary-v1',
            'status' => 'active_continued',
        ];
        $this->sessionTurns[$schoolId.':'.$successorSessionId] = $priorTurns;

        return new TextJourneyTurnReceipt(
            schoolId: $schoolId,
            sessionId: $successorSessionId,
            learnerId: $learnerId,
            channelRef: 'chan:'.$successorSessionId,
            messageRef: 'msg:continue:'.$successorSessionId,
            operationId: $operationId,
            turnSequence: $nextTurnSeq,
            deploymentId: 'dep-ru-primary-v1',
            stage: 'continued',
            profileDigest: $profileDigest,
            materialDigest: $materialDigest,
            settlementStatus: 'no_turn_charge',
            metadata: [
                'witness' => self::WITNESS_KIND,
                'predecessor_session_id' => $predecessorSessionId,
                'selection_revision' => $selectionRevision,
            ],
        );
    }

    public function qualifySafetyAndRecoveryMatrix(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $scenario,
        array $context = [],
    ): TextJourneyRecoveryDecision {
        return match ($scenario) {
            'happy_turn_completion' => new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: $scenario,
                outcome: 'recovered_complete',
                reservationAction: 'capture',
                replayPermitted: false,
                fencedEpoch: (int) ($context['epoch'] ?? 1),
                responseText: 'Подтверждённый ответ ассистента.',
                metadata: ['witness' => self::WITNESS_KIND],
            ),
            'consent_revoked_mid_turn' => new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: $scenario,
                outcome: 'revoked_terminated',
                reservationAction: 'release',
                replayPermitted: false,
                fencedEpoch: (int) ($context['epoch'] ?? 2),
                reason: 'consent_revoked_disclosure_blocked',
                metadata: ['witness' => self::WITNESS_KIND, 'disclosed' => false],
            ),
            'worker_restart_epoch_fence' => new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: $scenario,
                outcome: 'restarted_epoch_fenced',
                reservationAction: 'hold_reconcile',
                replayPermitted: false,
                fencedEpoch: ((int) ($context['epoch'] ?? 1)) + 1,
                reason: 'stale_worker_epoch_fenced_no_blind_replay',
                metadata: ['witness' => self::WITNESS_KIND],
            ),
            'unknown_usage_timeout' => new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: $scenario,
                outcome: 'unknown_usage_held',
                reservationAction: 'hold_reconcile',
                replayPermitted: false,
                fencedEpoch: (int) ($context['epoch'] ?? 1),
                reason: 'provider_usage_unknown_awaiting_reconciliation',
                metadata: ['witness' => self::WITNESS_KIND, 'zero_cost_fabricated' => false],
            ),
            default => new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: $scenario,
                outcome: 'refused_fail_closed',
                reservationAction: 'release',
                replayPermitted: false,
                fencedEpoch: (int) ($context['epoch'] ?? 1),
                reason: 'unrecognized_or_negative_safety_scenario',
                metadata: ['witness' => self::WITNESS_KIND],
            ),
        };
    }

    public function recoverInterruptedTurn(
        string $schoolId,
        string $sessionId,
        string $executionId,
        string $invocationId,
        int $executorEpoch,
        string $requestHash,
        string $consentStatus = 'active',
        string $usageCertainty = 'actual',
    ): TextJourneyRecoveryDecision {
        $fenced = $this->fencedEpochs[$schoolId.':'.$sessionId] ?? $executorEpoch;
        if ($executorEpoch < $fenced) {
            return new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: 'stale_epoch_recovery',
                outcome: 'restarted_epoch_fenced',
                reservationAction: 'hold_reconcile',
                replayPermitted: false,
                fencedEpoch: $fenced,
                reason: 'stale_executor_epoch_fenced',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        if ($consentStatus !== 'active') {
            return new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: 'consent_revoked_recovery',
                outcome: 'revoked_terminated',
                reservationAction: $usageCertainty === 'proven_not_sent' ? 'release' : 'hold_reconcile',
                replayPermitted: false,
                fencedEpoch: $executorEpoch,
                reason: 'consent_revoked_before_disclosure',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        if ($usageCertainty === 'unknown') {
            return new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: 'unknown_usage_recovery',
                outcome: 'unknown_usage_held',
                reservationAction: 'hold_reconcile',
                replayPermitted: false,
                fencedEpoch: $executorEpoch,
                reason: 'usage_certainty_unknown',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        if ($usageCertainty === 'proven_not_sent') {
            return new TextJourneyRecoveryDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                scenario: 'not_sent_recovery',
                outcome: 'refused_fail_closed',
                reservationAction: 'release',
                replayPermitted: true,
                fencedEpoch: $executorEpoch,
                reason: 'proven_not_dispatched_released',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        return new TextJourneyRecoveryDecision(
            schoolId: $schoolId,
            sessionId: $sessionId,
            scenario: 'actual_completed_recovery',
            outcome: 'recovered_complete',
            reservationAction: 'capture',
            replayPermitted: false,
            fencedEpoch: $executorEpoch,
            responseText: json_encode([
                'preview' => [
                    'ai_feedback' => [['task' => 1, 'comment' => 'Recovered text journey turn reply.']],
                    'ai_suggested_value' => '5',
                    'ai_confidence' => 0.96,
                ],
            ], JSON_THROW_ON_ERROR),
            metadata: [
                'witness' => self::WITNESS_KIND,
                'invocation_id' => $invocationId,
                'request_hash' => $requestHash,
            ],
        );
    }

    public function evaluatePilotAdmission(
        string $schoolId,
        string $learnerId,
        string $sessionId,
        string $environment,
        string $cohortRef,
        array $telemetrySnapshot,
    ): TextPilotAdmissionDecision {
        $cohortKey = $schoolId.':'.$cohortRef;
        $cohortState = $this->pilotCohorts[$cohortKey] ?? null;

        if ($cohortState !== null && $cohortState['rolled_back']) {
            return new TextPilotAdmissionDecision(
                schoolId: $schoolId,
                learnerId: $learnerId,
                sessionId: $sessionId,
                cohortRef: $cohortRef,
                state: 'pilot_rolled_back',
                goalTelemetryReady: true,
                latencySlaMet: false,
                costBudgetMet: true,
                safetyGateMet: true,
                rollbackReady: true,
                rollbackEpoch: $cohortState['epoch'],
                reason: $cohortState['reason'] ?? 'cohort_rolled_back',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $goalReady = (bool) ($telemetrySnapshot['goal_telemetry_ready'] ?? false);
        $latencyMs = (int) ($telemetrySnapshot['p95_latency_ms'] ?? 99999);
        $maxLatencyMs = (int) ($telemetrySnapshot['max_latency_ms'] ?? 2500);
        $costMinor = (int) ($telemetrySnapshot['session_cost_minor'] ?? 99999);
        $budgetMinor = (int) ($telemetrySnapshot['budget_limit_minor'] ?? 500);
        $safetyReady = (bool) ($telemetrySnapshot['safety_gate_ready'] ?? false);
        $rollbackReady = (bool) ($telemetrySnapshot['rollback_ready'] ?? false);
        $authorizedEnv = $environment === 'pilot_ru_limited';

        $latencyMet = $latencyMs <= $maxLatencyMs;
        $costMet = $costMinor <= $budgetMinor;

        if (! $authorizedEnv || ! $goalReady || ! $latencyMet || ! $costMet || ! $safetyReady || ! $rollbackReady) {
            return new TextPilotAdmissionDecision(
                schoolId: $schoolId,
                learnerId: $learnerId,
                sessionId: $sessionId,
                cohortRef: $cohortRef,
                state: 'pilot_denied',
                goalTelemetryReady: $goalReady,
                latencySlaMet: $latencyMet,
                costBudgetMet: $costMet,
                safetyGateMet: $safetyReady,
                rollbackReady: $rollbackReady,
                rollbackEpoch: 0,
                reason: ! $authorizedEnv ? 'environment_not_authorized_for_pilot' : 'pilot_telemetry_or_safety_gate_failed',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        return new TextPilotAdmissionDecision(
            schoolId: $schoolId,
            learnerId: $learnerId,
            sessionId: $sessionId,
            cohortRef: $cohortRef,
            state: 'pilot_admitted',
            goalTelemetryReady: true,
            latencySlaMet: true,
            costBudgetMet: true,
            safetyGateMet: true,
            rollbackReady: true,
            rollbackEpoch: 1,
            metadata: ['witness' => self::WITNESS_KIND, 'environment' => $environment],
        );
    }

    public function triggerPilotRollback(
        string $schoolId,
        string $cohortRef,
        string $reason,
        int $rollbackEpoch,
    ): TextPilotAdmissionDecision {
        $this->pilotCohorts[$schoolId.':'.$cohortRef] = [
            'cohort_ref' => $cohortRef,
            'rolled_back' => true,
            'epoch' => $rollbackEpoch,
            'reason' => $reason,
        ];

        return new TextPilotAdmissionDecision(
            schoolId: $schoolId,
            learnerId: 'cohort-wide',
            sessionId: 'cohort-wide',
            cohortRef: $cohortRef,
            state: 'pilot_rolled_back',
            goalTelemetryReady: true,
            latencySlaMet: false,
            costBudgetMet: true,
            safetyGateMet: true,
            rollbackReady: true,
            rollbackEpoch: $rollbackEpoch,
            reason: $reason,
            metadata: ['witness' => self::WITNESS_KIND],
        );
    }

    public function routeInvocation(
        string $schoolId,
        string $sessionId,
        string $invocationId,
        string $taskType,
        string $residencyPolicy,
        string $cacheKey,
        array $candidateDeployments,
        bool $allowFallback = true,
    ): DeploymentRouteDecision {
        $rejected = [];
        $primaryFailedId = null;

        foreach ($candidateDeployments as $idx => $candidate) {
            $depId = $candidate['deployment_id'];
            $residencyOk = $residencyPolicy === 'ru_local_only'
                ? ($candidate['region'] === 'ru-central1' && $candidate['residency_approved'] === true)
                : $candidate['residency_approved'] === true;

            if (! $residencyOk) {
                $rejected[] = $depId.':residency_denied';
                continue;
            }

            if (! $candidate['healthy']) {
                $rejected[] = $depId.':unhealthy';
                if ($primaryFailedId === null) {
                    $primaryFailedId = $depId;
                }
                if (! $allowFallback) {
                    break;
                }
                continue;
            }

            $usedFallback = $primaryFailedId !== null || $idx > 0;
            $namespace = $candidate['cache_namespace'] ?? $candidate['provider'];
            $warmHit = isset($this->warmCaches[$depId.':'.$namespace.':'.$cacheKey]);
            $cacheStatus = $usedFallback
                ? 'bypassed_on_fallback'
                : ($warmHit ? 'hit' : 'miss');

            return new DeploymentRouteDecision(
                schoolId: $schoolId,
                sessionId: $sessionId,
                invocationId: $invocationId,
                selectedDeploymentId: $depId,
                provider: $candidate['provider'],
                region: $candidate['region'],
                residencyCompliant: true,
                cacheStatus: $cacheStatus,
                usedFallback: $usedFallback,
                fallbackFromDeploymentId: $primaryFailedId,
                rejectedDeployments: $rejected,
                metadata: [
                    'witness' => self::WITNESS_KIND,
                    'task_type' => $taskType,
                    'residency_policy' => $residencyPolicy,
                ],
            );
        }

        throw new DomainException('MULTI_DEPLOYMENT_NO_COMPLIANT_HEALTHY_CANDIDATE');
    }

    public function recordFallbackAndUsage(
        string $schoolId,
        string $sessionId,
        string $invocationId,
        string $primaryDeploymentId,
        ?string $selectedDeploymentId,
        string $fallbackReason,
        int $promptTokens,
        int $cachedPromptTokens,
        int $completionTokens,
        int $costMinorUnits,
        string $certainty = 'actual',
    ): DeploymentInvocationUsageReceipt {
        $fallbackOccurred = $selectedDeploymentId !== null && $selectedDeploymentId !== $primaryDeploymentId;

        $settlementAction = match ($certainty) {
            'actual' => 'capture',
            'failed_before_dispatch' => 'release',
            default => 'hold_reconcile',
        };

        return new DeploymentInvocationUsageReceipt(
            schoolId: $schoolId,
            sessionId: $sessionId,
            invocationId: $invocationId,
            primaryDeploymentId: $primaryDeploymentId,
            selectedDeploymentId: $selectedDeploymentId,
            fallbackOccurred: $fallbackOccurred,
            fallbackReason: $fallbackReason,
            promptTokens: $certainty === 'failed_before_dispatch' ? 0 : $promptTokens,
            cachedPromptTokens: $certainty === 'failed_before_dispatch' ? 0 : $cachedPromptTokens,
            completionTokens: $certainty === 'failed_before_dispatch' ? 0 : $completionTokens,
            costMinorUnits: $certainty === 'failed_before_dispatch' ? 0 : $costMinorUnits,
            certainty: $certainty,
            settlementAction: $settlementAction,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'double_charge_prevented' => true,
            ],
        );
    }
}
