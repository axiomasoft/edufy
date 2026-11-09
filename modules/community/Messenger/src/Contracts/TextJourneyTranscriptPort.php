<?php

declare(strict_types=1);

namespace Messenger\Contracts;

interface TextJourneyTranscriptPort
{
    public function appendStudentTurnMessage(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $learnerId,
        string $sessionId,
        int $turnSequence,
        string $body,
        string $operationId,
    ): TextJourneyTranscriptReceipt;

    public function appendAssistantTurnReply(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $sourceMessage,
        string $learnerId,
        string $assistantRef,
        string $sessionId,
        int $turnSequence,
        string $replyBody,
        string $deliveryFence,
    ): TextJourneyTranscriptReceipt;

    /**
     * @return array{
     *     school_id: string,
     *     channel_ref: string,
     *     session_id: string,
     *     watermark: int,
     *     turns: list<array<string, mixed>>,
     *     witness?: string
     * }
     */
    public function readTurnHistory(
        string $schoolId,
        MessengerChannelRef $channel,
        string $learnerId,
        string $sessionId,
        ?int $afterTurnSequence = null,
    ): array;
}
