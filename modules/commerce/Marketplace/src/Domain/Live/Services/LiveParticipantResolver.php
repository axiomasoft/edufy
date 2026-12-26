<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Services;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktPurchase;

final readonly class LiveParticipantResolver
{
    /** @return list<string> Paid student identifiers for the listing at session start. */
    public function studentIdsForListing(string $listingId): array
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.live.services.liveparticipantresolver.studentIdsForListing', 'commerce');

        return $this->stringIds(MktPurchase::query()
            ->where('listing_id', $listingId)
            ->where('status', MktPurchaseStatus::Paid)
            ->orderBy('student_id')
            ->pluck('student_id'));
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    private function stringIds(iterable $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new \LogicException('Student id must be a string.');
            }
            $ids[] = $value;
        }

        return $ids;
    }
}
