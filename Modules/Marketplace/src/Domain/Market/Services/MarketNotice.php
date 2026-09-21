<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Marketplace\Domain\Market\Events\AuthorSuspended;
use Marketplace\Domain\Market\Events\AuthorVerified;
use Marketplace\Domain\Market\Events\ListingPublished;
use Marketplace\Domain\Market\Events\ModerationRequested;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Policies\MarketPolicy;
use Platform\Contracts\DomainEvent;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\TenantContext;

final readonly class MarketNotice
{
    public function __construct(
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private MarketPolicy $policy,
    ) {}

    public function authorVerified(string $profileId, ?string $actorId): void
    {
        $profile = MktAuthorProfile::query()->findOrFail($profileId);
        $this->publish(new AuthorVerified(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: ['user_id' => $profile->user_id, 'author_profile_id' => $profile->id, 'status' => 'verified'],
            actor: $this->actor($actorId),
        ));
    }

    public function authorSuspended(string $profileId, ?string $actorId): void
    {
        $profile = MktAuthorProfile::query()->findOrFail($profileId);
        $this->publish(new AuthorSuspended(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: ['user_id' => $profile->user_id, 'author_profile_id' => $profile->id, 'status' => 'suspended'],
            actor: $this->actor($actorId),
        ));
    }

    public function listingPublished(string $listingId, ?string $submissionId): void
    {
        $listing = MktListing::query()->findOrFail($listingId);
        $authorId = MktAuthorProfile::query()->whereKey($listing->author_profile_id)->value('user_id');
        if (! is_string($authorId)) {
            return;
        }
        $payload = ['user_id' => $authorId, 'listing_id' => $listing->id, 'status' => 'published'];
        if (is_string($submissionId)) {
            $payload['submission_id'] = $submissionId;
        }
        $this->publish(new ListingPublished(tenant: $this->tenant, registry: $this->registry, payload: $payload, actor: ['type' => 'system', 'id' => null]));
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function moderators(array $subject, string $status): void
    {
        $listingId = is_string($subject['listing_id'] ?? null) ? $subject['listing_id'] : (is_string($subject['id'] ?? null) ? $subject['id'] : null);
        $submissionId = is_string($subject['listing_id'] ?? null) ? ($subject['id'] ?? null) : null;
        if (! is_string($listingId)) {
            return;
        }
        foreach ($this->policy->moderatorIds() as $moderatorId) {
            $payload = ['user_id' => $moderatorId, 'listing_id' => $listingId, 'status' => $status];
            if (is_string($submissionId)) {
                $payload['submission_id'] = $submissionId;
            }
            $this->publish(new ModerationRequested(
                tenant: $this->tenant,
                registry: $this->registry,
                payload: $payload,
                actor: ['type' => 'system', 'id' => null],
            ));
        }
    }

    public function authorStatus(string $listingId, string $status): void
    {
        $listing = MktListing::query()->find($listingId);
        if ($listing === null) {
            return;
        }
        $authorId = MktAuthorProfile::query()->whereKey($listing->author_profile_id)->value('user_id');
        if (! is_string($authorId)) {
            return;
        }
        $this->publish(new ModerationRequested(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: ['user_id' => $authorId, 'listing_id' => $listingId, 'status' => $status],
            actor: ['type' => 'system', 'id' => null],
        ));
    }

    /** @param array{type: string, id: ?string} $actor */
    private function publish(DomainEvent $event): void
    {
        $this->events->publish($event);
    }

    /** @return array{type: string, id: ?string} */
    private function actor(?string $actorId): array
    {
        return $actorId === null || $actorId === 'system'
            ? ['type' => 'system', 'id' => null]
            : ['type' => 'user', 'id' => $actorId];
    }
}
