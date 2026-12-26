<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

final readonly class QuotaEffectResult
{
    public function __construct(
        public string $state,
        public string $reservationId,
        public ?int $stateVersion = null,
        public ?string $factId = null,
        public ?int $usageRevision = null,
        public ?string $usageRevisionDigest = null,
    ) {}
}
