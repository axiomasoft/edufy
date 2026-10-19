<?php

declare(strict_types=1);

namespace Marketplace\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;

/** @extends Factory<MktPurchase> */
final class MktPurchaseFactory extends Factory
{
    protected $model = MktPurchase::class;

    public function definition(): array
    {
        return [
            'listing_id' => MktListing::factory(),
            'buyer_id' => (string) Str::uuid7(),
            'student_id' => (string) Str::uuid7(),
            'amount' => '1990.00',
            'currency' => 'RUB',
            'commission_rate' => '0.1500',
            'commission_amount' => '298.50',
            'author_amount' => '1691.50',
            'status' => MktPurchaseStatus::Pending->value,
        ];
    }
}
