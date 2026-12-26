<?php

declare(strict_types=1);

namespace Edufy\Kernel\Entitlements;

final readonly class EntitlementCheckRequest
{
    public function __construct(
        public string $scopeKey,
        public string $slot,
        public ?string $actorId = null,
    ) {}
}
