<?php

declare(strict_types=1);

namespace Billing\Application\Entitlements;

use Billing\Domain\Models\Entitlement;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class AssignEntitlement
{
    public function __construct(
        private EntitlementRepository|false|null $entitlements = null,
        private AuditPort|false|null $audit = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(
        string $accountId,
        string $featureCode,
        bool $enabled,
        ?string $value = null,
        ?string $resetInterval = null,
        ?string $actorId = null,
    ): Entitlement {
        RuntimeOwnerAdmission::requireFor('commerce.application.entitlements.assignentitlement.execute', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use (
            $accountId,
            $featureCode,
            $enabled,
            $value,
            $resetInterval,
            $actorId,
        ): Entitlement {
            $entitlement = RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->upsert(
                accountId: $accountId,
                featureCode: $featureCode,
                enabled: $enabled,
                value: $value,
                resetInterval: $resetInterval,
            );

            RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(
                action: 'billing.entitlement.assigned',
                actorId: $actorId,
                objectType: 'credit_entitlement',
                objectId: $entitlement->id,
                payload: [
                    'account_id' => $accountId,
                    'feature_code' => $featureCode,
                    'enabled' => $enabled,
                    'value' => $value,
                    'reset_interval' => $resetInterval,
                ],
            ));

            return $entitlement;
        });
    }
}
