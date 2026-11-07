<?php

declare(strict_types=1);

namespace AiCore\Contracts\Journey;

final readonly class TextPilotAdmissionDecision
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $learnerId,
        public string $sessionId,
        public string $cohortRef,
        public string $state,
        public bool $goalTelemetryReady,
        public bool $latencySlaMet,
        public bool $costBudgetMet,
        public bool $safetyGateMet,
        public bool $rollbackReady,
        public int $rollbackEpoch,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
