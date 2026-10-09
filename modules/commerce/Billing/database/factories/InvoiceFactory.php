<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Invoice> */
final class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    public function definition(): array
    {
        return [
            'customer_type' => LegacyMorphTypes::SCHOOL,
            'customer_id' => (string) Str::uuid7(),
            'status' => InvoiceStatus::Draft->value,
            'currency' => 'RUB',
            'amount' => '1000.00',
            'items' => [['label' => 'credit pack', 'quantity' => 1, 'amount' => '1000.00']],
        ];
    }
}
