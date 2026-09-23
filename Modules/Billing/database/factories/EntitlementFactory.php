<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Domain\Enums\EntitlementFeature;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Entitlement> */
final class EntitlementFactory extends Factory
{
    protected $model = Entitlement::class;

    public function definition(): array
    {
        return [
            'account_id' => CreditAccount::factory(),
            'feature_code' => EntitlementFeature::AiCredits->value,
            'enabled' => true,
            'value' => '100.0000',
            'reset_interval' => 'month',
        ];
    }
}
