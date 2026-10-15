<?php

declare(strict_types=1);

namespace Billing\Application\Entitlements;

use Billing\Application\Ports\EntitlementGrants;

/**
 * C4.1: commerce.entitlements.check — answers only from commerce-owned rows (bil_credit_accounts, bil_entitlements),
 * read at call time (no cache, so a revoked grant is never served stale). No explicit `agent:<code>` entitlement for
 * the school → null: the agent default lives in the ai service and is applied by the consumer, never guessed here.
 */
final readonly class CheckAgentEntitlement
{
    public function __construct(private EntitlementGrants $grants) {}

    public function check(string $schoolId, string $agentCode): ?bool
    {
        return $this->grants->grantFor(schoolId: $schoolId, featureCode: 'agent:'.$agentCode);
    }
}
