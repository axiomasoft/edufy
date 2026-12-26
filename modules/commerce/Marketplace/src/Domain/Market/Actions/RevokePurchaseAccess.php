<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class RevokePurchaseAccess
{
    public function __construct(private StateMachinePort|false|null $machines = null, private TenantContext|false|null $tenant = null) {}

    public function execute(string $purchaseId, string $actorId): void
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.revokepurchaseaccess.execute', 'commerce');
        RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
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
