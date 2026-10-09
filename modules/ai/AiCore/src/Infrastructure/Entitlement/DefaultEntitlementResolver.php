<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Entitlement;

use AiCore\Domain\Models\AiAgent;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;

final readonly class DefaultEntitlementResolver implements EntitlementPort
{
    public function __construct(private AuditPort|false|null $audit = null) {}

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.entitlement.defaultentitlementresolver.isAgentEnabled');
        $agent = AiAgent::query()->where('code', $agentCode)->first();

        $enabled = $agent !== null && $agent->is_active && $agent->default_enabled;

        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
            action: 'billing.entitlement.agent_unchecked',
            schoolId: $schoolId,
            objectType: 'ai_agent',
            objectId: $agent?->id,
            payload: [
                'agent_code' => $agentCode,
                'enabled' => $enabled,
                'source' => 'default_enabled_and_is_active',
            ],
        ));

        return $enabled;
    }

    public function creditGrant(string $schoolId): ?string
    {
        return null;
    }
}
