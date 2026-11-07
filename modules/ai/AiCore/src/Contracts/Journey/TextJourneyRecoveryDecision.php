<?php

declare(strict_types=1);

namespace AiCore\Contracts\Journey;

final readonly class TextJourneyRecoveryDecision
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $sessionId,
        public string $scenario,
        public string $outcome,
        public string $reservationAction,
        public bool $replayPermitted,
        public int $fencedEpoch,
        public ?string $responseText = null,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
