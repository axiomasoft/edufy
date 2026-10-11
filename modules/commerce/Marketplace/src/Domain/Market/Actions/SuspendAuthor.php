<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Marketplace\Domain\Market\Services\MarketNotice;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class SuspendAuthor
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private MarketNotice|false|null $notice = null,
    ) {}

    public function handle(string $profileId, string $actorId, string $reason): string
    {
        OwnerAdmission::require('commerce.domain.market.actions.suspendauthor.handle');

        return OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'author.suspend',
            subjectType: 'mkt_author_profile',
            subjectId: $profileId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId, 'reason' => $reason],
        ));
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function recorded(array $subject, ?string $actorId): null
    {
        $profileId = $subject['id'] ?? null;
        if (is_string($profileId)) {
            OwnerAdmission::resolve($this->notice, MarketNotice::class)->authorSuspended(profileId: $profileId, actorId: $actorId);
        }

        return null;
    }
}
