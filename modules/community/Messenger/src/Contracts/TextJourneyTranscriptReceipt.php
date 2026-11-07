<?php

declare(strict_types=1);

namespace Messenger\Contracts;

final readonly class TextJourneyTranscriptReceipt
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $channelRef,
        public string $messageRef,
        public string $sessionId,
        public int $turnSequence,
        public string $role,
        public string $status,
        public int $watermark,
        public bool $replayed = false,
        public ?string $deliveryFence = null,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
