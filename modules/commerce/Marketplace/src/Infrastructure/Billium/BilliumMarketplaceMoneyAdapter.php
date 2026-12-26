<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Billium;

use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Marketplace\Contracts\Cutover\MarketplaceCutoverDecision;
use Marketplace\Contracts\Cutover\MarketplaceMoneyCutoverPort;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;

final readonly class BilliumMarketplaceMoneyAdapter implements MarketplaceMoneyCutoverPort
{
    public function __construct(private BilliumCutoverQualificationPort $billing, private AuthorLedger $ledger) {}

    public function qualifyPurchaseAndAuthorPayoutCutover(
        string $purchaseId, string $authorId, string $paymentId, string $payoutKey,
        int $grossMinor, int $commissionMinor, int $netMinor, string $currency, string $externalStatus, bool $cutoverAdmitted = false,
    ): MarketplaceCutoverDecision {
        if ($currency !== 'RUB' || $commissionMinor < 0 || $netMinor <= 0 || $grossMinor <= 0 || $grossMinor - $netMinor !== $commissionMinor) {
            throw new InvalidArgumentException('marketplace_cutover_invalid_split_conservation');
        }
        $purchase = MktPurchase::query()->where('payment_id', $paymentId)->findOrFail($purchaseId);
        $this->assertPurchaseTerms($purchase, $authorId, $grossMinor, $commissionMinor, $netMinor, $currency);
        if (in_array($externalStatus, ['confirmed_settled', 'succeeded'], true) && $purchase->status !== MktPurchaseStatus::Paid) {
            throw new DomainException('marketplace_paid_purchase_required');
        }
        $buyerKind = $purchase->student_id === $purchase->buyer_id ? 'student' : 'parent';
        $accountRef = 'acct:'.$buyerKind.':'.$purchase->buyer_id;
        // The immutable Billium intent is the payout key. Its charge operation is the purchase's unique payment ID.
        $receipt = $this->billing->reconcileExternalMoneyOutcome($accountRef, $payoutKey, $paymentId, $externalStatus, $grossMinor, $cutoverAdmitted);

        return DB::transaction(function () use ($purchaseId, $authorId, $paymentId, $payoutKey, $grossMinor,
            $commissionMinor, $netMinor, $currency, $externalStatus, $cutoverAdmitted, $receipt, $purchase) {
            $locked = MktPurchase::query()->lockForUpdate()->findOrFail($purchaseId);
            if ($locked->payment_id !== $paymentId || $locked->buyer_id !== $purchase->buyer_id || $locked->student_id !== $purchase->student_id) {
                throw new DomainException('marketplace_purchase_binding_conflict');
            }
            $this->assertPurchaseTerms($locked, $authorId, $grossMinor, $commissionMinor, $netMinor, $currency);
            $hold = $receipt->reservationState !== 'captured';
            if (! $hold) {
                if ($locked->status !== MktPurchaseStatus::Paid) {
                    throw new DomainException('marketplace_paid_purchase_required');
                }
                $entry = $this->ledger->recordSaleIncome($locked, $authorId);
            }

            return new MarketplaceCutoverDecision(true, $hold ? 'held_external_no_payout_release' : 'settled_in_edufy_author_ledger',
                $purchaseId, $authorId, $paymentId, $payoutKey, $grossMinor, $commissionMinor, $netMinor, $currency,
                $externalStatus, $hold, 'edufy.marketplace', $cutoverAdmitted, $receipt->replayed && ($hold || ! $entry->wasRecentlyCreated),
                witnessKind: $receipt->witnessKind);
        });
    }

    private function assertPurchaseTerms(MktPurchase $purchase, string $authorId, int $grossMinor, int $commissionMinor, int $netMinor, string $currency): void
    {
        if ($purchase->currency !== $currency || $purchase->listing()->value('author_profile_id') !== $authorId
            || bcmul($purchase->amount, '100', 0) !== (string) $grossMinor
            || bcmul($purchase->commission_amount, '100', 0) !== (string) $commissionMinor
            || bcmul($purchase->author_amount, '100', 0) !== (string) $netMinor) {
            throw new DomainException('marketplace_purchase_binding_conflict');
        }
    }
}
