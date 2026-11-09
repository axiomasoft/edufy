<?php

declare(strict_types=1);

namespace AiCore\Application\Journey;

use AiCore\Contracts\Journey\TextJourneyTurnReceipt;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

/**
 * Connects native teacher profile/compiler/material read and student message/Turn/history/status/continuation
 * to an admitted deployment (I32).
 */
final readonly class OrchestrateTextLearningJourney
{
    public function __construct(
        private TextLearningJourneyPort $journey,
        private TenantContext $tenant,
    ) {}

    public function admitAndStart(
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
        if (! $this->outsideLocalTransaction()) {
            throw new DomainException('TEXT_JOURNEY_REQUIRES_NO_ENCLOSING_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        if (trim($profileDigest) === '' || trim($materialDigest) === '' || trim($consentRef) === '' || trim($deploymentId) === '') {
            throw new DomainException('TEXT_JOURNEY_MISSING_ADMISSION_INPUTS');
        }

        return $this->journey->admitDeploymentAndStartJourney(
            schoolId: $schoolId,
            sessionId: $sessionId,
            learnerId: $learnerId,
            topicId: $topicId,
            selectionRevision: $selectionRevision,
            profileDigest: $profileDigest,
            materialDigest: $materialDigest,
            consentRef: $consentRef,
            deploymentId: $deploymentId,
        );
    }

    public function executeTurn(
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
        if (! $this->outsideLocalTransaction()) {
            throw new DomainException('TEXT_JOURNEY_REQUIRES_NO_ENCLOSING_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($turnSequence < 1 || trim($studentMessage) === '' || trim($operationId) === '') {
            throw new DomainException('TEXT_JOURNEY_INVALID_TURN_ENVELOPE');
        }

        return $this->journey->executeStudentTurn(
            schoolId: $schoolId,
            sessionId: $sessionId,
            learnerId: $learnerId,
            channelRef: $channelRef,
            messageRef: $messageRef,
            operationId: $operationId,
            turnSequence: $turnSequence,
            studentMessage: $studentMessage,
            profileDigest: $profileDigest,
            materialDigest: $materialDigest,
            consentRef: $consentRef,
            deploymentId: $deploymentId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function readHistoryAndStatus(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $channelRef,
        ?int $afterTurnSequence = null,
    ): array {
        TenantKey::assertColumn($this->tenant, $schoolId);

        return $this->journey->readJourneyHistoryAndStatus(
            schoolId: $schoolId,
            sessionId: $sessionId,
            learnerId: $learnerId,
            channelRef: $channelRef,
            afterTurnSequence: $afterTurnSequence,
        );
    }

    public function continueSession(
        string $schoolId,
        string $predecessorSessionId,
        string $successorSessionId,
        string $learnerId,
        string $operationId,
        string $selectionRevision,
        string $profileDigest,
        string $materialDigest,
    ): TextJourneyTurnReceipt {
        if (! $this->outsideLocalTransaction()) {
            throw new DomainException('TEXT_JOURNEY_REQUIRES_NO_ENCLOSING_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($predecessorSessionId === $successorSessionId) {
            throw new DomainException('TEXT_JOURNEY_SUCCESSOR_MUST_BE_DISTINCT');
        }

        return $this->journey->continueJourneySession(
            schoolId: $schoolId,
            predecessorSessionId: $predecessorSessionId,
            successorSessionId: $successorSessionId,
            learnerId: $learnerId,
            operationId: $operationId,
            selectionRevision: $selectionRevision,
            profileDigest: $profileDigest,
            materialDigest: $materialDigest,
        );
    }

    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }
}
