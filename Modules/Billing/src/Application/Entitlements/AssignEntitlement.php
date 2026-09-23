<?php

declare(strict_types=1);

namespace Billing\Application\Entitlements;

use Billing\Domain\Models\Entitlement;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\TenantContext;

final readonly class AssignEntitlement
{
    public function __construct(
        private EntitlementRepository $entitlements,
        private AuditPort $audit,
        private TenantContext $tenant,
    ) {}

    public function execute(
        string $accountId,
        string $featureCode,
        bool $enabled,
        ?string $value = null,
        ?string $resetInterval = null,
        ?string $actorId = null,
    ): Entitlement {
        return $this->tenant->runPlatform(function () use (
            $accountId,
            $featureCode,
            $enabled,
            $value,
            $resetInterval,
            $actorId,
        ): Entitlement {
            $entitlement = $this->entitlements->upsert(
                accountId: $accountId,
                featureCode: $featureCode,
                enabled: $enabled,
                value: $value,
                resetInterval: $resetInterval,
            );

            $this->audit->write(new AuditRecord(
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
