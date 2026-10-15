<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: commerce capability is not available in the ai service until its consumer wiring (isAgentEnabled: pending:C4.2, AI flow over commerce.entitlements.check; creditGrant: see closed-iteration debt); every call throws before any SQL/IO. */
final class CommerceEntitlementPort implements EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        throw new CapabilityUnavailable('ai.commerce.entitlement_port.isAgentEnabled', 'commerce', 'pending:C4.2');
    }

    public function creditGrant(string $schoolId): ?string
    {
        throw new CapabilityUnavailable('ai.commerce.entitlement_port.creditGrant', 'commerce', 'pending:C4.2');
    }
}
