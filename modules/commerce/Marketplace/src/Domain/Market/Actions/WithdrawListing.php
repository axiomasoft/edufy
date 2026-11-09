<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class WithdrawListing
{
    public function __construct(private StateMachinePort|false|null $machines = null, private TenantContext|false|null $tenant = null) {}

    public function handle(string $listingId, string $actorId): string
    {
        OwnerAdmission::require('commerce.domain.market.actions.withdrawlisting.handle');

        return OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'course.withdraw',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }

    /** @param array<string, mixed> $subject */
    public function recorded(array $subject): null
    {
        return null;
    }
}
