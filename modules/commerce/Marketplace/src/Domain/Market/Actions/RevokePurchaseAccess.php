<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class RevokePurchaseAccess
{
    public function __construct(private StateMachinePort|false|null $machines = null, private TenantContext|false|null $tenant = null) {}

    public function execute(string $purchaseId, string $actorId): void
    {
        OwnerAdmission::require('commerce.domain.market.actions.revokepurchaseaccess.execute');
        OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'course.revoke_access',
            subjectType: 'mkt_purchase',
            subjectId: $purchaseId,
            actorId: $actorId,
        ));
    }

    /** @param array<string, mixed> $subject */
    public function recorded(array $subject): null
    {
        return null;
    }
}
