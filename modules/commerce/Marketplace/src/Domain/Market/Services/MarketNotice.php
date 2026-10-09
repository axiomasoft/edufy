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
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MarketNotice
{
    public function __construct(
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
        private MarketPolicy|false|null $policy = null,
    ) {}

    public function authorVerified(string $profileId, ?string $actorId): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.marketnotice.authorVerified');
        $profile = MktAuthorProfile::query()->findOrFail($profileId);
        $this->publish(new AuthorVerified(
            tenant: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: ['user_id' => $profile->user_id, 'author_profile_id' => $profile->id, 'status' => 'verified'],
            actor: $this->actor($actorId),
        ));
    }

    public function authorSuspended(string $profileId, ?string $actorId): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.marketnotice.authorSuspended');
        $profile = MktAuthorProfile::query()->findOrFail($profileId);
        $this->publish(new AuthorSuspended(
            tenant: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: ['user_id' => $profile->user_id, 'author_profile_id' => $profile->id, 'status' => 'suspended'],
            actor: $this->actor($actorId),
        ));
    }

    public function listingPublished(string $listingId, ?string $submissionId): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.marketnotice.listingPublished');
        $listing = MktListing::query()->findOrFail($listingId);
        $authorId = MktAuthorProfile::query()->whereKey($listing->author_profile_id)->value('user_id');
        if (! is_string($authorId)) {
            return;
        }
        $payload = ['user_id' => $authorId, 'listing_id' => $listing->id, 'status' => 'published'];
        if (is_string($submissionId)) {
            $payload['submission_id'] = $submissionId;
        }
        $this->publish(new ListingPublished(tenant: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class), registry: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class), payload: $payload, actor: ['type' => 'system', 'id' => null]));
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function moderators(array $subject, string $status): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.marketnotice.moderators');
        $listingId = is_string($subject['listing_id'] ?? null) ? $subject['listing_id'] : (is_string($subject['id'] ?? null) ? $subject['id'] : null);
        $submissionId = is_string($subject['listing_id'] ?? null) ? ($subject['id'] ?? null) : null;
        if (! is_string($listingId)) {
            return;
        }
        foreach (\Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->policy, \Marketplace\Domain\Market\Policies\MarketPolicy::class)->moderatorIds() as $moderatorId) {
            $payload = ['user_id' => $moderatorId, 'listing_id' => $listingId, 'status' => $status];
            if (is_string($submissionId)) {
                $payload['submission_id'] = $submissionId;
            }
            $this->publish(new ModerationRequested(
                tenant: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
                registry: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
                payload: $payload,
                actor: ['type' => 'system', 'id' => null],
            ));
        }
    }

    public function authorStatus(string $listingId, string $status): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.marketnotice.authorStatus');
        $listing = MktListing::query()->find($listingId);
        if ($listing === null) {
            return;
        }
        $authorId = MktAuthorProfile::query()->whereKey($listing->author_profile_id)->value('user_id');
        if (! is_string($authorId)) {
            return;
        }
        $this->publish(new ModerationRequested(
            tenant: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: ['user_id' => $authorId, 'listing_id' => $listingId, 'status' => $status],
            actor: ['type' => 'system', 'id' => null],
        ));
    }

    private function publish(DomainEvent $event): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.marketnotice.publish');
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish($event);
    }

    /** @return array{type: string, id: ?string} */
    private function actor(?string $actorId): array
    {
        return $actorId === null || $actorId === 'system'
            ? ['type' => 'system', 'id' => null]
            : ['type' => 'user', 'id' => $actorId];
    }
}
