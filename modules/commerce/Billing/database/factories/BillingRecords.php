<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;

final class BillingRecords
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     */
    public static function firstOrCreateAccount(array $attributes, array $values): CreditAccount
    {
        return CreditAccount::query()->firstOrCreate(attributes: $attributes, values: $values);
    }

    /** @param array<string, mixed> $attributes */
    public static function entitlement(array $attributes = []): Entitlement
    {
        return Entitlement::factory()->create($attributes);
    }
}
