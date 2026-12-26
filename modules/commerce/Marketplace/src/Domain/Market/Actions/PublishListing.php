<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Services\MarketNotice;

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
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.publishlisting.recorded', 'commerce');
        MktListing::query()->whereKey($listingId)->update(['published_at' => now()]);
        $submissionId = $payload['_approving_submission_id'] ?? null;
        RuntimeOwnerAdmission::resolveCollaborator($this->notice, MarketNotice::class)->listingPublished(listingId: $listingId, submissionId: is_string($submissionId) ? $submissionId : null);

        return null;
    }
}
