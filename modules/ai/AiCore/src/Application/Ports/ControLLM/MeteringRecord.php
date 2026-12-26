<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

final readonly class MeteringRecord
{
    public function __construct(
        public string $callId,
        public string $state,
        public ?string $externalReservationRef = null,
        public string $reservedCreditsMinor = '0',
        public ?string $settledCreditsMinor = null,
        public ?int $stateVersion = null,
    ) {}
}
