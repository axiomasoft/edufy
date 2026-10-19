<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\WebhookStatus;
use Billing\Domain\Models\PaymentWebhook;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PaymentWebhook> */
final class PaymentWebhookFactory extends Factory
{
    protected $model = PaymentWebhook::class;

    public function definition(): array
    {
        return [
            'provider' => PaymentProvider::Yookassa->value,
            'external_event_id' => fake()->uuid(),
            'payload' => ['event' => 'payment.succeeded'],
            'status' => WebhookStatus::Received->value,
        ];
    }
}
