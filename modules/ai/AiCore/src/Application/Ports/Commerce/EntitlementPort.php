<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Current agent enablement is owned by commerce.entitlements.check. */
interface EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool;
}
