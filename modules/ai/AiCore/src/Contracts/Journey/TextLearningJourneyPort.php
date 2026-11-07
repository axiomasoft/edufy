<?php

declare(strict_types=1);

namespace AiCore\Contracts\Journey;

interface TextLearningJourneyPort
{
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
    ): TextJourneyTurnReceipt;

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
    ): TextJourneyTurnReceipt;

    /**
     * @return array{
     *     session_id: string,
     *     school_id: string,
     *     learner_id: string,
     *     channel_ref: string,
     *     deployment_id: string,
     *     status: string,
     *     turns: list<array<string, mixed>>,
     *     witness?: string
     * }
     */
    public function readJourneyHistoryAndStatus(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $channelRef,
        ?int $afterTurnSequence = null,
    ): array;

    public function continueJourneySession(
        string $schoolId,
        string $predecessorSessionId,
        string $successorSessionId,
        string $learnerId,
        string $operationId,
        string $selectionRevision,
        string $profileDigest,
        string $materialDigest,
    ): TextJourneyTurnReceipt;
}
