<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use Edufy\Runtime\CapabilityUnavailable;

/** Missing Commerce configuration refuses before any SQL/IO. */
final class CommerceEntitlementPort implements EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        throw new CapabilityUnavailable('ai.commerce.entitlement_port.isAgentEnabled', 'commerce', 'wire_not_configured');
    }
}
