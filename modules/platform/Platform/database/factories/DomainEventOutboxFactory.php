<?php

declare(strict_types=1);

namespace Platform\Database\Factories;

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Platform\Domain\Models\DomainEventOutbox;

/** @extends Factory<DomainEventOutbox> */
final class DomainEventOutboxFactory extends Factory
{
    protected $model = DomainEventOutbox::class;

    public function definition(): array
    {
        return ['name' => 'platform.fixture.created', 'schema_version' => 1, 'owner_module' => 'platform', 'school_id' => app(TenantContext::class)->key()->storedId(), 'actor_type' => 'system', 'actor_id' => null, 'payload' => [], 'occurred_at' => now(), 'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()];
    }
}
