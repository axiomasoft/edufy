<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Domain\Market\Services\MarketNotice;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class RemoveListing
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private MarketNotice $notice,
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
            $this->notice->authorStatus(listingId: $listingId, status: $status);
        }

        return null;
    }

    private function edge(string $edge, string $listingId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
            edge: $edge,
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }
}
