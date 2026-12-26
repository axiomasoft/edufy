<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use DomainException;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktPurchase;

final readonly class AuthorLedger
{
    public function recordSaleIncome(MktPurchase $purchase, string $authorProfileId): MktAuthorLedgerEntry
    {
        return $this->appendIdempotent(
            authorProfileId: $authorProfileId,
            currency: $purchase->currency,
            delta: $purchase->author_amount,
            entryType: MktLedgerEntryType::SaleIncome,
            purchaseId: $purchase->id,
            idempotencyConstraint: 'mkt_author_ledger_sale_income_uniq',
        )['entry'];
    }

    public function recordRefundReversal(MktPurchase $purchase, string $authorProfileId): MktAuthorLedgerEntry
    {
        $negative = bcsub('0', DecimalString::of($purchase->author_amount), 2);

        return $this->appendIdempotent(
            authorProfileId: $authorProfileId,
            currency: $purchase->currency,
            delta: $negative,
            entryType: MktLedgerEntryType::RefundReversal,
            purchaseId: $purchase->id,
            idempotencyConstraint: 'mkt_author_ledger_refund_reversal_uniq',
        )['entry'];
    }

    /**
     * @param  array<string, mixed>  $reference
     * @return array{entry: MktAuthorLedgerEntry, created: bool}
     */
    public function recordPayout(
        string $authorProfileId,
        string $currency,
        string $amount,
        string $referenceKey,
        array $reference,
    ): array {
        $positive = DecimalString::of($amount);
        $normalized = bcadd($positive, '0', 2);
        if (bccomp($positive, '0', 4) <= 0 || bccomp($positive, $normalized, 4) !== 0) {
            throw new DomainException('Payout amount must be positive with at most two decimal places.');
        }
        if ($currency !== 'RUB') {
            throw new DomainException('Author payouts support RUB only.');
        }
        if ($referenceKey === '' || trim($referenceKey) !== $referenceKey || strlen($referenceKey) > 100) {
            throw new DomainException('A confirmed payout reference key is required.');
        }

        return $this->appendIdempotent(
            authorProfileId: $authorProfileId,
            currency: $currency,
            delta: bcsub('0', $normalized, 2),
            entryType: MktLedgerEntryType::Payout,
            payoutReferenceKey: $referenceKey,
            payoutReference: $reference,
            idempotencyConstraint: 'mkt_author_ledger_payout_ref_uniq',
        );
    }

    /**
     * @param  array<string, mixed>|null  $payoutReference
     * @return array{entry: MktAuthorLedgerEntry, created: bool}
     */
    private function appendIdempotent(
        string $authorProfileId,
        string $currency,
        string $delta,
        MktLedgerEntryType $entryType,
        ?string $purchaseId = null,
        ?string $payoutReferenceKey = null,
        ?array $payoutReference = null,
        string $idempotencyConstraint = '',
    ): array {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.authorledger.appendIdempotent', 'commerce');
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Author ledger writes require an active database transaction.');
        }
        if ($currency !== 'RUB') {
            throw new DomainException('Author ledger supports RUB only.');
        }

        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            'marketplace-author-ledger:'.$authorProfileId.':'.$currency,
        ]);

        $existing = $this->existing($entryType, $purchaseId, $authorProfileId, $payoutReferenceKey);
        if ($existing !== null) {
            $this->assertSamePayload($existing, $authorProfileId, $currency, $delta, $entryType, $purchaseId, $payoutReferenceKey, $payoutReference);

            return ['entry' => $existing, 'created' => false];
        }

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $tail = MktAuthorLedgerEntry::query()
                ->where('author_profile_id', $authorProfileId)
                ->where('currency', $currency)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
            $balanceAfter = $tail === null
                ? DecimalString::of($delta)
                : bcadd(DecimalString::of($tail->balance_after), DecimalString::of($delta), 2);

            try {
                $entry = DB::transaction(fn (): MktAuthorLedgerEntry => MktAuthorLedgerEntry::query()->create([
                    'author_profile_id' => $authorProfileId,
                    'currency' => $currency,
                    'prev_entry_id' => $tail?->id,
                    'delta' => $delta,
                    'balance_after' => $balanceAfter,
                    'entry_type' => $entryType->value,
                    'purchase_id' => $purchaseId,
                    'payout_reference_key' => $payoutReferenceKey,
                    'payout_reference' => $payoutReference,
                ]));

                return ['entry' => $entry, 'created' => true];
            } catch (UniqueConstraintViolationException $exception) {
                if ($this->isConstraint($exception, $idempotencyConstraint)) {
                    $existing = $this->existing($entryType, $purchaseId, $authorProfileId, $payoutReferenceKey);
                    if ($existing === null) {
                        throw $exception;
                    }
                    $this->assertSamePayload($existing, $authorProfileId, $currency, $delta, $entryType, $purchaseId, $payoutReferenceKey, $payoutReference);

                    return ['entry' => $existing, 'created' => false];
                }
                if (! $this->isConstraint($exception, 'mkt_author_ledger_chain_uniq') || $attempt === 3) {
                    throw $exception;
                }
            }
        }

        throw new LogicException('Author ledger chain retry budget exhausted.');
    }

    private function existing(
        MktLedgerEntryType $entryType,
        ?string $purchaseId,
        string $authorProfileId,
        ?string $payoutReferenceKey,
    ): ?MktAuthorLedgerEntry {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.authorledger.existing', 'commerce');
        $query = MktAuthorLedgerEntry::query()->where('entry_type', $entryType->value);
        if ($entryType === MktLedgerEntryType::Payout) {
            return $query->where('author_profile_id', $authorProfileId)
                ->where('payout_reference_key', $payoutReferenceKey)->first();
        }

        return $query->where('purchase_id', $purchaseId)->first();
    }

    /** @param array<string, mixed>|null $payoutReference */
    private function assertSamePayload(
        MktAuthorLedgerEntry $existing,
        string $authorProfileId,
        string $currency,
        string $delta,
        MktLedgerEntryType $entryType,
        ?string $purchaseId,
        ?string $payoutReferenceKey,
        ?array $payoutReference,
    ): void {
        if ($existing->author_profile_id !== $authorProfileId
            || $existing->currency !== $currency
            || bccomp(DecimalString::of($existing->delta), DecimalString::of($delta), 2) !== 0
            || $existing->entry_type !== $entryType
            || $existing->purchase_id !== $purchaseId
            || $existing->payout_reference_key !== $payoutReferenceKey
            || $existing->payout_reference != $payoutReference) {
            throw new DomainException('Idempotency reference conflicts with the recorded author ledger payload.');
        }
    }

    private function isConstraint(UniqueConstraintViolationException $exception, string $constraint): bool
    {
        return $constraint !== '' && ($exception->index === $constraint || str_contains($exception->getMessage(), $constraint));
    }
}
