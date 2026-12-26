<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Application\Ports\Identity\ConsentService;
use Marketplace\Application\Ports\Identity\ConsentType;

final readonly class LivePurchaseConsentGate
{
    public function __construct(private ConsentService|false|null $consents = null) {}

    public function allows(string $listingKind, string $listingId, string $studentId): bool
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.livepurchaseconsentgate.allows', 'commerce');
        if ($listingKind === 'recorded') {
            return true;
        }

        if ($listingKind !== 'live') {
            return false;
        }

        $consent = RuntimeOwnerAdmission::resolveCollaborator($this->consents, ConsentService::class)->currentScoped(
            studentId: $studentId,
            type: ConsentType::MarketplaceLiveParticipation->value,
            scopeType: 'mkt_listings',
            scopeId: $listingId,
        );

        return $consent !== null && $consent->granted;
    }
}
