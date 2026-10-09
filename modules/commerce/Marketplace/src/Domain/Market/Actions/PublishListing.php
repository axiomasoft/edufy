<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Services\MarketNotice;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class PublishListing
{
    public function __construct(private MarketNotice|false|null $notice = null) {}

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function recorded(array $subject, array $payload): null
    {
        $listingId = $subject['id'] ?? null;
        if (! is_string($listingId)) {
            return null;
        }
        OwnerAdmission::require('commerce.domain.market.actions.publishlisting.recorded');
        MktListing::query()->whereKey($listingId)->update(['published_at' => now()]);
        $submissionId = $payload['_approving_submission_id'] ?? null;
        OwnerAdmission::resolve($this->notice, MarketNotice::class)->listingPublished(listingId: $listingId, submissionId: is_string($submissionId) ? $submissionId : null);

        return null;
    }
}
