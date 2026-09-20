<?php

declare(strict_types=1);

namespace Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Platform\Domain\Models\DomainEventInbox;

/** @extends Factory<DomainEventInbox> */
final class DomainEventInboxFactory extends Factory
{
    protected $model = DomainEventInbox::class;

    public function definition(): array
    {
        return ['event_id' => (string) Str::uuid7(), 'consumer_key' => 'platform.fixture', 'processed_at' => now()];
    }
}
