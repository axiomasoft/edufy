<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class MktPurchaseReadRepository
{
    public function idForPayment(string $paymentId): ?string
    {
        OwnerAdmission::require('commerce.infrastructure.market.mktpurchasereadrepository.idForPayment');
        $id = MktPurchase::query()->where('payment_id', $paymentId)->value('id');

        return is_string($id) ? $id : null;
    }

    public function find(string $purchaseId): ?MktPurchase
    {
        OwnerAdmission::require('commerce.infrastructure.market.mktpurchasereadrepository.find');

        return MktPurchase::query()->find($purchaseId);
    }
}
