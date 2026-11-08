<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Contracts\Cutover\MarketplaceCutoverDecision;
use Marketplace\Contracts\Cutover\MarketplaceMoneyCutoverPort;

final class UnavailableMarketplaceMoneyCutover implements MarketplaceMoneyCutoverPort
{
    public function qualifyPurchaseAndAuthorPayoutCutover(
        string $purchaseId,
        string $authorId,
        string $paymentId,
        string $payoutKey,
        int $grossMinor,
        int $commissionMinor,
        int $netMinor,
        string $currency,
        string $externalStatus,
        bool $cutoverAdmitted = false,
    ): MarketplaceCutoverDecision {
        throw new CapabilityUnavailable('commerce.marketplace.billium_cutover_qualification', 'commerce', 'qualified_billium_and_sandbox_protocol_not_configured');
    }
}
