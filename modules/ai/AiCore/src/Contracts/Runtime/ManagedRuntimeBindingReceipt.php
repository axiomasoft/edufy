<?php

declare(strict_types=1);

namespace AiCore\Contracts\Runtime;

final readonly class ManagedRuntimeBindingReceipt
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $sessionId,
        public string $agentCode,
        public string $actorId,
        public int $executorEpoch,
        public string $profileDigest,
        public string $consentRef,
        public string $status,
        public bool $laravelCompatible = true,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
