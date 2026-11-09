<?php

declare(strict_types=1);

namespace Messenger\Contracts;

final readonly class AssistantTranscriptDeliveryReceipt
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $channelRef,
        public string $sourceMessageRef,
        public ?string $replyMessageRef,
        public string $assistantRef,
        public string $sessionRef,
        public string $stage,
        public bool $replayed,
        public string $deliveryFence,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
