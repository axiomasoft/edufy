<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Marketplace\Application\Ports\Identity\ConsentService;
use Marketplace\Application\Ports\Identity\ConsentType;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class LivePurchaseConsentGate
{
    public function __construct(private ConsentService|false|null $consents = null) {}

    public function allows(string $listingKind, string $listingId, string $studentId): bool
    {
        OwnerAdmission::require('commerce.domain.market.services.livepurchaseconsentgate.allows');
        if ($listingKind === 'recorded') {
            return true;
        }

        if ($listingKind !== 'live') {
            return false;
        }

        $consent = OwnerAdmission::resolve($this->consents, ConsentService::class)->currentScoped(
            studentId: $studentId,
            type: ConsentType::MarketplaceLiveParticipation->value,
            scopeType: 'mkt_listings',
            scopeId: $listingId,
        );

        return $consent !== null && $consent->granted;
    }
}
