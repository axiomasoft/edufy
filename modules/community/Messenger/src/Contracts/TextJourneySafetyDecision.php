<?php

declare(strict_types=1);

namespace Messenger\Contracts;

final readonly class TextJourneySafetyDecision
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $channelRef,
        public string $messageRef,
        public string $scenario,
        public string $verdict,
        public bool $disclosedToStudent,
        public int $watermark,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
