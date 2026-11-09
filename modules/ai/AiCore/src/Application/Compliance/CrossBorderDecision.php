<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Domain\Compliance\Enums\CrossBorderDenyReason;

final readonly class CrossBorderDecision
{
    public function __construct(
        public bool $allowed,
        public ?CrossBorderDenyReason $reason = null,
    ) {}

    public static function allow(): self
    {
        return new self(allowed: true);
    }

    public static function deny(CrossBorderDenyReason $reason): self
    {
        return new self(allowed: false, reason: $reason);
    }
}
