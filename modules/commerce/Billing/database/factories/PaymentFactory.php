<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<Payment> */
final class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'customer_type' => (new School)->getMorphClass(),
            'customer_id' => (string) Str::uuid7(),
            'provider' => PaymentProvider::Yookassa->value,
            'external_id' => fake()->uuid(),
            'amount' => '1000.00',
            'currency' => 'RUB',
            'status' => PaymentStatus::Pending->value,
        ];
    }

    public function manual(): static
    {
        return $this->state(fn (): array => [
            'provider' => PaymentProvider::Manual->value,
            'external_id' => null,
        ]);
    }
}
