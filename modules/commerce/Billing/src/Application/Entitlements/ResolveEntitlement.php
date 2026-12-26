<?php

declare(strict_types=1);

namespace Billing\Application\Entitlements;

use Billing\Contracts\AgentDefaultStateReader;
use Billing\Contracts\EntitlementPort;
use Billing\Domain\Enums\EntitlementFeature;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ResolveEntitlement implements EntitlementPort
{
    public function __construct(
        private EntitlementRepository|false|null $entitlements = null,
        private AgentDefaultStateReader|false|null $agentDefaults = null,
        private AuditPort|false|null $audit = null,
    ) {}

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.entitlements.resolveentitlement.isAgentEnabled', 'commerce');
        $accountId = RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->accountIdForSchool(schoolId: $schoolId);
        if ($accountId !== null) {
            $row = RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->findForAccount(
                accountId: $accountId,
                featureCode: 'agent:'.$agentCode,
            );

            if ($row !== null) {
                return $row->enabled;
            }
        }

        $agent = RuntimeOwnerAdmission::resolveCollaborator($this->agentDefaults, AgentDefaultStateReader::class)->find(agentCode: $agentCode);
        $enabled = $agent !== null && $agent->enabled;

        RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(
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
        $accountId = RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->accountIdForSchool(schoolId: $schoolId);
        if ($accountId === null) {
            return null;
        }

        $row = RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->findForAccount(
            accountId: $accountId,
            featureCode: EntitlementFeature::AiCredits->value,
        );

        if ($row === null || ! $row->enabled || $row->value === null) {
            return null;
        }

        return (string) $row->value;
    }
}
