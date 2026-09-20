<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class ProviderGateDecision
{
    private function __construct(
        public bool $allowed,
        public ?ProviderDispatchDenyReason $denyReason = null,
        public ?string $message = null,
    ) {}

    public static function allow(): self
    {
        return new self(allowed: true);
    }

    public static function deny(ProviderDispatchDenyReason $reason, string $message): self
    {
        return new self(allowed: false, denyReason: $reason, message: $message);
    }
}
