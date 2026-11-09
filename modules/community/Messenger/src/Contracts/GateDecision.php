<?php

declare(strict_types=1);

namespace Messenger\Contracts;

final readonly class GateDecision
{
    private function __construct(public bool $allowed, public ?GateDenyCode $denyCode = null) {}

    public static function allow(): self
    {
        return new self(allowed: true);
    }

    public static function deny(GateDenyCode $code): self
    {
        return new self(allowed: false, denyCode: $code);
    }
}
