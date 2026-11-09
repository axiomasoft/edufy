<?php

declare(strict_types=1);

namespace Marketplace\Contracts\Cutover;

interface MarketplaceMoneyCutoverPort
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
    ): MarketplaceCutoverDecision;
}
