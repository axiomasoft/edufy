<?php

declare(strict_types=1);

namespace AiCore\Contracts\ChatTranscript;

final readonly class SourceCustodyDecision
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public bool $allowed,
        public string $sourceRef,
        public int $sourceRevision,
        public int $watermark,
        public bool $closed,
        public ?string $payloadId = null,
        public bool $redacted = false,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
