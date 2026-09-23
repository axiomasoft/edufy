<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktPurchase;

final readonly class AuthorLedger
{
    public function recordSaleIncome(MktPurchase $purchase, string $authorProfileId): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Author ledger writes require an active database transaction.');
        }

        try {
            $this->append(
                authorProfileId: $authorProfileId,
                currency: $purchase->currency,
                delta: $purchase->author_amount,
                entryType: MktLedgerEntryType::SaleIncome,
                purchaseId: $purchase->id,
            );
        } catch (UniqueConstraintViolationException) {
            // Idempotent: sale_income partial unique on purchase_id.
        }
    }

    public function recordRefundReversal(MktPurchase $purchase, string $authorProfileId): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Author ledger writes require an active database transaction.');
        }

        $negative = bcsub('0', DecimalString::of($purchase->author_amount), 2);

        try {
            $this->append(
                authorProfileId: $authorProfileId,
                currency: $purchase->currency,
                delta: $negative,
                entryType: MktLedgerEntryType::RefundReversal,
                purchaseId: $purchase->id,
            );
        } catch (UniqueConstraintViolationException) {
            // Idempotent refund reversal.
        }
    }

    private function append(
        string $authorProfileId,
        string $currency,
        string $delta,
        MktLedgerEntryType $entryType,
        string $purchaseId,
    ): void {
        $tail = MktAuthorLedgerEntry::query()
            ->where('author_profile_id', $authorProfileId)
            ->where('currency', $currency)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $prevId = $tail?->id;
        $balanceAfter = $tail === null
            ? DecimalString::of($delta)
            : bcadd(DecimalString::of($tail->balance_after), DecimalString::of($delta), 2);

        MktAuthorLedgerEntry::query()->create([
            'author_profile_id' => $authorProfileId,
            'currency' => $currency,
            'prev_entry_id' => $prevId,
            'delta' => $delta,
            'balance_after' => $balanceAfter,
            'entry_type' => $entryType->value,
            'purchase_id' => $purchaseId,
        ]);
    }
}
