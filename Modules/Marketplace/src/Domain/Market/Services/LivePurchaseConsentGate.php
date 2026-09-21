<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

/** P13.9 will replace with Identity consent port; recorded listings bypass checks. */
final readonly class LivePurchaseConsentGate
{
    public function allows(string $listingKind, string $authorProfileId, string $studentId): bool
    {
        if ($listingKind === 'recorded') {
            return true;
        }

        return false;
    }
}
