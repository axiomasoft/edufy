<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Policies;

use Marketplace\Application\Ports\Identity\PlatformModerationReader;
use Illuminate\Contracts\Container\Container;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Services\PurchaseGuard;

final readonly class MarketPolicy
{
    public function __construct(private Container $container) {}

    /**
     * @param  array<string, mixed>  $subject
     */
    public function author(?string $actorId, array $subject): bool
    {
        $ownerId = $this->ownerId($subject);

        return $actorId !== null && $actorId !== 'system' && $ownerId !== null && $ownerId === $actorId;
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function moderator(?string $actorId, array $subject): bool
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.policies.marketpolicy.moderator');
        $ownerId = $this->ownerId($subject);

        return $actorId !== null && $actorId !== 'system' && $ownerId !== $actorId
            && $this->container->make(PlatformModerationReader::class)->canReviewClubVetting(userId: $actorId);
    }

    public function system(?string $actorId): bool
    {
        return $actorId === null || $actorId === 'system';
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    public function buyer(?string $actorId, array $subject): bool
    {
        $buyerId = $subject['buyer_id'] ?? $actorId;

        return is_string($buyerId)
            && $this->container->make(PurchaseGuard::class)->isBuyerAdult(buyerId: $buyerId);
    }

    /** @return list<string> */
    public function moderatorIds(): array
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.policies.marketpolicy.moderatorIds');
        return $this->container->make(PlatformModerationReader::class)->actorIdsForClubVetting();
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    private function ownerId(array $subject): ?string
    {
        if (is_string($subject['user_id'] ?? null)) {
            return $subject['user_id'];
        }

        $profileId = $subject['author_profile_id'] ?? null;
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.policies.marketpolicy.ownerId');
        if (! is_string($profileId) && is_string($subject['listing_id'] ?? null)) {
            $profileId = MktListing::query()->whereKey($subject['listing_id'])->value('author_profile_id');
        }
        if (! is_string($profileId)) {
            return null;
        }

        $userId = MktAuthorProfile::query()->whereKey($profileId)->value('user_id');

        return is_string($userId) ? $userId : null;
    }
}
