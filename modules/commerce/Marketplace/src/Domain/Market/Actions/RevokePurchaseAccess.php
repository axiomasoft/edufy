<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class RevokePurchaseAccess
{
    public function __construct(private StateMachinePort|false|null $machines = null, private TenantContext|false|null $tenant = null) {}

    public function execute(string $purchaseId, string $actorId): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.revokepurchaseaccess.execute');
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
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
