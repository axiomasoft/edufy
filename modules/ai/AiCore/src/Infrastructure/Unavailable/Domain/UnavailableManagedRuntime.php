<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Runtime\ManagedOutcomeRecoveryDecision;
use AiCore\Contracts\Runtime\ManagedRuntimeBindingReceipt;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableManagedRuntime implements ManagedRuntimePort
{
    public function bindRuntime(
        string $schoolId,
        string $sessionId,
        string $agentCode,
        string $actorId,
        int $executorEpoch,
        string $profileDigest,
        string $consentRef,
    ): ManagedRuntimeBindingReceipt {
        throw new CapabilityUnavailable('ai.agentools.managed_runtime', 'ai', 'laravel13_managed_entry_not_configured');
    }

    public function advanceEpoch(
        string $schoolId,
        string $sessionId,
        int $previousEpoch,
        int $nextEpoch,
        string $reason = 'worker_reclaim',
    ): ManagedRuntimeBindingReceipt {
        throw new CapabilityUnavailable('ai.agentools.managed_runtime', 'ai', 'laravel13_managed_entry_not_configured');
    }

    public function assertEpochCurrent(
        string $schoolId,
        string $sessionId,
        int $executorEpoch,
    ): bool {
        throw new CapabilityUnavailable('ai.agentools.managed_runtime', 'ai', 'laravel13_managed_entry_not_configured');
    }

    public function recoverOutcome(
        string $schoolId,
        string $invocationId,
        string $runId,
        int $executorEpoch,
        string $requestHash,
    ): ManagedOutcomeRecoveryDecision {
        throw new CapabilityUnavailable('ai.agentools.managed_runtime', 'ai', 'laravel13_managed_entry_not_configured');
    }

    public function verifyIncomingPackagePin(
        string $package,
        string $baselineRevision,
        string $candidateRevision,
    ): array {
        throw new CapabilityUnavailable('ai.agentools.managed_runtime', 'ai', 'changed_compatible_incoming_capability_not_configured');
    }
}
