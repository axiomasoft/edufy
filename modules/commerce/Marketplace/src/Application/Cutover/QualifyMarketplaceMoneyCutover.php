<?php

declare(strict_types=1);

namespace Marketplace\Application\Cutover;

use InvalidArgumentException;
use Marketplace\Contracts\Cutover\MarketplaceCutoverDecision;
use Marketplace\Contracts\Cutover\MarketplaceMoneyCutoverPort;

/**
 * Qualifies Marketplace author payout/purchase settlement reconciliation and unknown external
 * money hold under Billium cutover qualification while preserving Edufy writer custody (I44 / H06).
 */
final readonly class QualifyMarketplaceMoneyCutover
{
    public function __construct(
        private MarketplaceMoneyCutoverPort $port,
    ) {}

    public function qualifySettlement(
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
        foreach ([$purchaseId, $authorId, $paymentId, $payoutKey] as $id) {
            if (trim($id) === '') {
                throw new InvalidArgumentException('marketplace_cutover_missing_identifier');
            }
        }
        if ($currency !== 'RUB') {
            throw new InvalidArgumentException('marketplace_cutover_requires_rub_currency');
        }
        if ($grossMinor <= 0 || $commissionMinor < 0 || $netMinor <= 0 || ($commissionMinor + $netMinor) !== $grossMinor) {
            throw new InvalidArgumentException('marketplace_cutover_invalid_split_conservation');
        }
        if (! in_array($externalStatus, ['timeout_unknown', 'lost_accept', 'confirmed_settled', 'proven_not_sent'], true)) {
            throw new InvalidArgumentException('marketplace_cutover_invalid_external_status');
        }

        return $this->port->qualifyPurchaseAndAuthorPayoutCutover(
            purchaseId: $purchaseId,
            authorId: $authorId,
            paymentId: $paymentId,
            payoutKey: $payoutKey,
            grossMinor: $grossMinor,
            commissionMinor: $commissionMinor,
            netMinor: $netMinor,
            currency: $currency,
            externalStatus: $externalStatus,
            cutoverAdmitted: $cutoverAdmitted,
        );
    }
}
