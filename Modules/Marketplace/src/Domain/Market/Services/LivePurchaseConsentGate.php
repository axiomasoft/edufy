<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Identity\Contracts\ConsentService;
use Identity\Domain\Enums\ConsentType;

final readonly class LivePurchaseConsentGate
{
    public function __construct(private ConsentService $consents) {}

    public function allows(string $listingKind, string $listingId, string $studentId): bool
    {
        if ($listingKind === 'recorded') {
            return true;
        }

        if ($listingKind !== 'live') {
            return false;
        }

        $consent = $this->consents->currentScoped(
            studentId: $studentId,
            type: ConsentType::MarketplaceLiveParticipation->value,
            scopeType: 'mkt_listings',
            scopeId: $listingId,
        );

        return $consent !== null && $consent->granted;
    }
}
