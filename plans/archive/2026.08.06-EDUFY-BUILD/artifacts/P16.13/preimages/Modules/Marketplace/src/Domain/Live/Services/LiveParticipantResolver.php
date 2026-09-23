<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Services;

use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktPurchase;

final readonly class LiveParticipantResolver
{
    /** @return list<string> Paid student identifiers for the listing at session start. */
    public function studentIdsForListing(string $listingId): array
    {
        return MktPurchase::query()
            ->where('listing_id', $listingId)
            ->where('status', MktPurchaseStatus::Paid)
            ->orderBy('student_id')
            ->pluck('student_id')
            ->all();
    }
}
