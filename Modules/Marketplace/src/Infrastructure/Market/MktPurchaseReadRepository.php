<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Marketplace\Domain\Market\Models\MktPurchase;

final readonly class MktPurchaseReadRepository
{
    public function idForPayment(string $paymentId): ?string
    {
        $id = MktPurchase::query()->where('payment_id', $paymentId)->value('id');

        return is_string($id) ? $id : null;
    }

    public function find(string $purchaseId): ?MktPurchase
    {
        return MktPurchase::query()->find($purchaseId);
    }
}
