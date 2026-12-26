<?php

declare(strict_types=1);

namespace Edufy\Kernel\Entitlements;

final readonly class EntitlementDecision
{
    public function __construct(
        public bool $allowed,
        public string $reason = 'ok',
        public ?int $limit = null,
        public ?int $used = null,
        public ?int $policyEpoch = null,
    ) {}

    public static function allow(?int $policyEpoch = null): self
    {
        return new self(true, 'ok', policyEpoch: $policyEpoch);
    }

    public static function deny(string $reason, ?int $policyEpoch = null): self
    {
        return new self(false, $reason, policyEpoch: $policyEpoch);
    }
}
