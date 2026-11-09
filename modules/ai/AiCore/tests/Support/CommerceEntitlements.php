<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Application\Ports\Commerce\EntitlementPort;

/**
 * Commerce owns agent entitlements (commerce.entitlements.check); the ai consumer adapter requires owner wiring.
 * Unconfigured owner protocols remain unavailable. Owner double: every agent is enabled unless a test disables it; no credit grant by default.
 */
final class CommerceEntitlements implements EntitlementPort
{
    /** @var array<string, true> "school|agent" */
    private array $disabled = [];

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

    public function enable(string $schoolId, string $agentCode): void
    {
        unset($this->disabled[$schoolId.'|'.$agentCode]);
    }

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        return ! isset($this->disabled[$schoolId.'|'.$agentCode]);
    }
}
