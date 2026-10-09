<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Carbon\CarbonImmutable;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktPurchase;

final readonly class MktPurchaseStoreRepository
{
    /**
     * @param  array{
     *     listing_id: string,
     *     buyer_id: string,
     *     student_id: string,
     *     payment_id: string,
     *     amount: string,
     *     currency: string,
     *     commission_rate: string,
     *     commission_amount: string,
     *     author_amount: string,
     * }  $data
     */
    public function insertPending(array $data): string
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.market.mktpurchasestorerepository.insertPending');
        $purchase = MktPurchase::query()->create([
            'listing_id' => $data['listing_id'],
            'buyer_id' => $data['buyer_id'],
            'student_id' => $data['student_id'],
            'payment_id' => $data['payment_id'],
            'amount' => $data['amount'],
            'currency' => $data['currency'],
            'commission_rate' => $data['commission_rate'],
            'commission_amount' => $data['commission_amount'],
            'author_amount' => $data['author_amount'],
            'status' => MktPurchaseStatus::Pending->value,
        ]);

        $id = $purchase->getKey();
        if (! is_string($id)) {
            throw new \LogicException('Purchase identifier must be a UUID string.');
        }

        return $id;
    }

    public function markPaidAt(string $purchaseId, CarbonImmutable $paidAt): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.market.mktpurchasestorerepository.markPaidAt');
        MktPurchase::query()->whereKey($purchaseId)->update([
            'paid_at' => $paidAt,
        ]);
    }
}
