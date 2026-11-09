<?php

declare(strict_types=1);

namespace AiCore\Contracts\Runtime;

final readonly class ManagedOutcomeRecoveryDecision
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $invocationId,
        public string $runId,
        public int $executorEpoch,
        public string $stage,
        public string $certainty,
        public string $action,
        public string $requestHash,
        public ?string $responseText = null,
        public string $reservationAction = 'retain',
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
