<?php

declare(strict_types=1);

namespace Marketplace\Tests\Support;

use Marketplace\Contracts\Cutover\MarketplaceCutoverDecision;
use Marketplace\Contracts\Cutover\MarketplaceMoneyCutoverPort;
use RuntimeException;

final class SyntheticP12MarketplaceCutoverWitnesses implements MarketplaceMoneyCutoverPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_MARKETPLACE_BILLIUM_CUTOVER_P12_WITNESS';

    /** @var array<string, array<string, mixed>> */
    public array $payouts = [];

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
        if (isset($this->payouts[$payoutKey])) {
            $existing = $this->payouts[$payoutKey];
            if ($existing['purchase_id'] !== $purchaseId || $existing['gross_minor'] !== $grossMinor) {
                throw new RuntimeException('payout_key_binding_conflict');
            }
            if ($existing['external_status'] === $externalStatus) {
                return new MarketplaceCutoverDecision(
                    qualified: true,
                    status: $existing['status'],
                    purchaseId: $purchaseId,
                    authorId: $authorId,
                    paymentId: $paymentId,
                    payoutKey: $payoutKey,
                    grossMinor: $grossMinor,
                    commissionMinor: $commissionMinor,
                    netMinor: $netMinor,
                    currency: $currency,
                    externalStatus: $externalStatus,
                    settlementHold: $existing['settlement_hold'],
                    writerCustodyOwner: 'edufy.marketplace',
                    cutoverAdmitted: false,
                    replayed: true,
                    reason: $existing['reason'],
                    witnessKind: self::WITNESS_KIND,
                );
            }
        }

        $isUnknown = in_array($externalStatus, ['timeout_unknown', 'lost_accept'], true);
        $status = match ($externalStatus) {
            'timeout_unknown', 'lost_accept' => 'held_unknown_external_no_payout_release',
            'confirmed_settled' => 'settled_in_edufy_author_ledger',
            'proven_not_sent' => 'aborted_before_external_dispatch',
        };
        $reason = $isUnknown
            ? 'external_money_unknown_holds_author_payout_and_purchase'
            : 'writer_custody_preserved_with_edufy_marketplace';

        $this->payouts[$payoutKey] = [
            'purchase_id' => $purchaseId,
            'author_id' => $authorId,
            'payment_id' => $paymentId,
            'gross_minor' => $grossMinor,
            'commission_minor' => $commissionMinor,
            'net_minor' => $netMinor,
            'external_status' => $externalStatus,
            'status' => $status,
            'settlement_hold' => $isUnknown,
            'reason' => $reason,
        ];

        return new MarketplaceCutoverDecision(
            qualified: true,
            status: $status,
            purchaseId: $purchaseId,
            authorId: $authorId,
            paymentId: $paymentId,
            payoutKey: $payoutKey,
            grossMinor: $grossMinor,
            commissionMinor: $commissionMinor,
            netMinor: $netMinor,
            currency: $currency,
            externalStatus: $externalStatus,
            settlementHold: $isUnknown,
            writerCustodyOwner: 'edufy.marketplace',
            cutoverAdmitted: false,
            replayed: false,
            reason: $reason,
            witnessKind: self::WITNESS_KIND,
        );
    }
}
