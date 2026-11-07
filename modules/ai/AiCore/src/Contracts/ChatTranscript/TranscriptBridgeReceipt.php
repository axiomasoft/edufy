<?php

declare(strict_types=1);

namespace AiCore\Contracts\ChatTranscript;

final readonly class TranscriptBridgeReceipt
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $channelRef,
        public string $messageRef,
        public string $turnRef,
        public string $runRef,
        public string $sessionRef,
        public string $assistantRef,
        public string $stage,
        public bool $replayed,
        public string $disclosurePolicyRef,
        public ?string $replyText = null,
        public ?string $reservationId = null,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
