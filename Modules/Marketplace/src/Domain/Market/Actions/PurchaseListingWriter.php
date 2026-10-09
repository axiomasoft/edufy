<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Services\CommissionResolver;
use Marketplace\Infrastructure\Market\MarketplacePaymentRegistrar;
use Marketplace\Infrastructure\Market\MktPurchaseStoreRepository;

final readonly class PurchaseListingWriter
{
    public function __construct(
        private CommissionResolver|false|null $commission = null,
        private MarketplacePaymentRegistrar|false|null $payments = null,
        private MktPurchaseStoreRepository|false|null $purchases = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function createFromPayload(array $payload): string
    {
        $listingId = $this->stringField(data: $payload, key: 'listing_id');
        $buyerId = $this->stringField(data: $payload, key: 'buyer_id');
        $studentId = $this->stringField(data: $payload, key: 'student_id');
        $externalId = $payload['external_id'] ?? null;
        $externalId = is_string($externalId) && $externalId !== '' ? $externalId : null;

        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.purchaselistingwriter.createFromPayload');
        return DB::transaction(function () use ($listingId, $buyerId, $studentId, $externalId): string {
            $listing = MktListing::query()->lockForUpdate()->findOrFail($listingId);
            $amounts = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->commission, \Marketplace\Domain\Market\Services\CommissionResolver::class)->amountsForListing(listing: $listing);

            $paymentId = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->payments, \Marketplace\Infrastructure\Market\MarketplacePaymentRegistrar::class)->registerPending(
                buyerId: $buyerId,
                amount: $amounts['amount'],
                currency: 'RUB',
                externalId: $externalId,
            );

            return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->purchases, \Marketplace\Infrastructure\Market\MktPurchaseStoreRepository::class)->insertPending([
                'listing_id' => $listingId,
                'buyer_id' => $buyerId,
                'student_id' => $studentId,
                'payment_id' => $paymentId,
                'amount' => $amounts['amount'],
                'currency' => 'RUB',
                'commission_rate' => $amounts['commission_rate'],
                'commission_amount' => $amounts['commission_amount'],
                'author_amount' => $amounts['author_amount'],
            ]);
        });
    }

    /** @param array<string, mixed> $data */
    private function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new LogicException("Purchase payload field [{$key}] must be a non-empty string.");
        }

        return $value;
    }
}
