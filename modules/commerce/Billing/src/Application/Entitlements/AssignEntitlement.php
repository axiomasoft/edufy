<?php

declare(strict_types=1);

namespace Billing\Application\Entitlements;

use Billing\Domain\Models\Entitlement;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;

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
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.entitlements.assignentitlement.execute');
        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use (
            $accountId,
            $featureCode,
            $enabled,
            $value,
            $resetInterval,
            $actorId,
        ): Entitlement {
            $entitlement = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->entitlements, \Billing\Infrastructure\Entitlements\EntitlementRepository::class)->upsert(
                accountId: $accountId,
                featureCode: $featureCode,
                enabled: $enabled,
                value: $value,
                resetInterval: $resetInterval,
            );

            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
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
