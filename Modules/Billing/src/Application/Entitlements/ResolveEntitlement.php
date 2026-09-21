<?php

declare(strict_types=1);

namespace Billing\Application\Entitlements;

use Billing\Contracts\AgentDefaultStateReader;
use Billing\Contracts\EntitlementPort;
use Billing\Domain\Enums\EntitlementFeature;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;

final readonly class ResolveEntitlement implements EntitlementPort
{
    public function __construct(
        private EntitlementRepository $entitlements,
        private AgentDefaultStateReader $agentDefaults,
        private AuditPort $audit,
    ) {}

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        $accountId = $this->entitlements->accountIdForSchool(schoolId: $schoolId);
        if ($accountId !== null) {
            $row = $this->entitlements->findForAccount(
                accountId: $accountId,
                featureCode: 'agent:'.$agentCode,
            );

            if ($row !== null) {
                return $row->enabled;
            }
        }

        $agent = $this->agentDefaults->find(agentCode: $agentCode);
        $enabled = $agent !== null && $agent->enabled;

        $this->audit->write(new AuditRecord(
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
        $accountId = $this->entitlements->accountIdForSchool(schoolId: $schoolId);
        if ($accountId === null) {
            return null;
        }

        $row = $this->entitlements->findForAccount(
            accountId: $accountId,
            featureCode: EntitlementFeature::AiCredits->value,
        );

        if ($row === null || ! $row->enabled || $row->value === null) {
            return null;
        }

        return (string) $row->value;
    }
}
