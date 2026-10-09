<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\MarketNotice;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class RelistListing
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private MarketNotice|false|null $notice = null,
    ) {}

    public function handle(string $listingId, string $actorId): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.relistlisting.handle');
        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'course.relist',
            subjectType: 'mkt_listing',
            subjectId: $listingId,
            actorId: $actorId,
            payload: ['_actor_id' => $actorId],
        ));
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function openSubmission(array $subject, ?string $actorId): null
    {
        $listingId = $subject['id'] ?? null;
        if (! is_string($listingId) || ! is_string($actorId)) {
            return null;
        }
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.relistlisting.openSubmission');
        $submission = MktSubmission::query()->create([
            'listing_id' => $listingId,
            'submitted_by' => $actorId,
            'status' => 'submitted',
        ]);
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->notice, \Marketplace\Domain\Market\Services\MarketNotice::class)->moderators(subject: $submission->attributesToArray(), status: 'submitted');

        return null;
    }
}
