<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\MarketNotice;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class RelistListing
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private MarketNotice $notice,
    ) {}

    public function handle(string $listingId, string $actorId): string
    {
        return $this->tenant->runPlatform(fn (): string => $this->machines->fire(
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
        $submission = MktSubmission::query()->create([
            'listing_id' => $listingId,
            'submitted_by' => $actorId,
            'status' => 'submitted',
        ]);
        $this->notice->moderators(subject: $submission->attributesToArray(), status: 'submitted');

        return null;
    }
}
