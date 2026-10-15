<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Application\Ports\Commerce\EntitlementPort;

/**
 * C4.2-X3: commerce owns agent entitlements (commerce.entitlements.check); the ai consumer adapter is wired in C4.2
 * (Unavailable until then). Owner double: every agent is enabled unless a test disables it; no credit grant by default.
 */
final class CommerceEntitlements implements EntitlementPort
{
    /** @var array<string, true> "school|agent" */
    private array $disabled = [];

    /** @var array<string, string> schoolId => grant id */
    private array $grants = [];

    public static function bind(): self
    {
        $double = new self;
        app()->bind(EntitlementPort::class, fn (): self => $double);
        app()->instance(self::class, $double);

        return $double;
    }

    public function disable(string $schoolId, string $agentCode): void
    {
        $this->disabled[$schoolId.'|'.$agentCode] = true;
    }

    public function grantCredits(string $schoolId, string $grantId): void
    {
        $this->grants[$schoolId] = $grantId;
    }

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        return ! isset($this->disabled[$schoolId.'|'.$agentCode]);
    }

    public function creditGrant(string $schoolId): ?string
    {
        return $this->grants[$schoolId] ?? null;
    }
}
