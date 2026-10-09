<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Domain\Market\Services\MarketNotice;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class RemoveListing
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private MarketNotice|false|null $notice = null,
    ) {}

    public function handle(string $listingId, string $actorId): string
    {
        return $this->edge(edge: 'course.remove', listingId: $listingId, actorId: $actorId);
    }

    public function hide(string $listingId, string $actorId): string
    {
        return $this->edge(edge: 'course.hide', listingId: $listingId, actorId: $actorId);
    }

    public function unhide(string $listingId, string $actorId): string
    {
        return $this->edge(edge: 'course.unhide', listingId: $listingId, actorId: $actorId);
    }

    /** @param array<string, mixed> $subject */
    public function notifyAuthor(array $subject, string $status): null
    {
        $listingId = $subject['id'] ?? null;
        if (is_string($listingId)) {
            \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->notice, \Marketplace\Domain\Market\Services\MarketNotice::class)->authorStatus(listingId: $listingId, status: $status);
        }

        return null;
    }

    private function edge(string $edge, string $listingId, string $actorId): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.removelisting.edge');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: $edge,
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }
}
