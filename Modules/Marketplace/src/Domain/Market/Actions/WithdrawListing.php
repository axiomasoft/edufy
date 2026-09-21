<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class WithdrawListing
{
    public function __construct(private StateMachinePort $machines, private TenantContext $tenant) {}

    public function handle(string $listingId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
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
