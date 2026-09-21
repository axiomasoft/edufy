<?php

declare(strict_types=1);

namespace Marketplace\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;

/** @extends Factory<MktAuthorLedgerEntry> */
final class MktAuthorLedgerEntryFactory extends Factory
{
    protected $model = MktAuthorLedgerEntry::class;

    public function definition(): array
    {
        return [
            'author_profile_id' => MktAuthorProfile::factory(),
            'currency' => 'RUB',
            'delta' => '100.00',
            'balance_after' => '100.00',
            'entry_type' => MktLedgerEntryType::Adjustment->value,
        ];
    }

    public function saleIncome(?MktPurchase $purchase = null): static
    {
        return $this->state(function () use ($purchase): array {
            $purchase ??= MktPurchase::factory()->create();
            $authorProfileId = MktListing::query()->whereKey($purchase->listing_id)->value('author_profile_id');

            return [
                'author_profile_id' => $authorProfileId,
                'purchase_id' => $purchase->id,
                'entry_type' => MktLedgerEntryType::SaleIncome->value,
                'delta' => $purchase->author_amount,
                'balance_after' => $purchase->author_amount,
            ];
        });
    }
}
