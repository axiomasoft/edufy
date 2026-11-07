<?php

declare(strict_types=1);

namespace AiCore\Contracts\Journey;

final readonly class TextJourneyTurnReceipt
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $sessionId,
        public string $learnerId,
        public string $channelRef,
        public string $messageRef,
        public string $operationId,
        public int $turnSequence,
        public string $deploymentId,
        public string $stage,
        public string $profileDigest,
        public string $materialDigest,
        public ?string $replyText = null,
        public ?string $replyMessageRef = null,
        public int $tokensIn = 0,
        public int $tokensOut = 0,
        public int $latencyMs = 0,
        public string $settlementStatus = 'pending',
        public bool $replayed = false,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
