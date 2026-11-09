<?php

declare(strict_types=1);

namespace AiCore\Contracts\Runtime;

interface ManagedRuntimePort
{
    public function bindRuntime(
        string $schoolId,
        string $sessionId,
        string $agentCode,
        string $actorId,
        int $executorEpoch,
        string $profileDigest,
        string $consentRef,
    ): ManagedRuntimeBindingReceipt;

    public function advanceEpoch(
        string $schoolId,
        string $sessionId,
        int $previousEpoch,
        int $nextEpoch,
        string $reason = 'worker_reclaim',
    ): ManagedRuntimeBindingReceipt;

    public function assertEpochCurrent(
        string $schoolId,
        string $sessionId,
        int $executorEpoch,
    ): bool;

    public function recoverOutcome(
        string $schoolId,
        string $invocationId,
        string $runId,
        int $executorEpoch,
        string $requestHash,
    ): ManagedOutcomeRecoveryDecision;

    /**
     * @return array{package: string, baseline_revision: string, candidate_revision: string, changed: bool, static_intake_reused: bool, status: string, witness?: string}
     */
    public function verifyIncomingPackagePin(
        string $package,
        string $baselineRevision,
        string $candidateRevision,
    ): array;
}
