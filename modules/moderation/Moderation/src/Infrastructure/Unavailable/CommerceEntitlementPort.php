<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Commerce\EntitlementPort;

/** A2.4: commerce capability is not available in the moderation service until pending:C4.1; every call throws before any SQL/IO. */
final class CommerceEntitlementPort implements EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        throw new CapabilityUnavailable('moderation.commerce.entitlement_port.isAgentEnabled', 'commerce', 'pending:moderation.commerce.entitlement_port.isAgentEnabled');
    }

    public function creditGrant(string $schoolId): ?string
    {
        throw new CapabilityUnavailable('moderation.commerce.entitlement_port.creditGrant', 'commerce', 'pending:moderation.commerce.entitlement_port.creditGrant');
    }
}
