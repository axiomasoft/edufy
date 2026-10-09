<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Database\Factories\DomainEventOutboxFactory;

/**
 * @property string $id
 * @property string $status
 * @property string|null $claimed_by
 * @property int $schema_version
 * @property CarbonImmutable $occurred_at
 * @property string $name
 * @property string|null $actor_id
 * @property string|null $actor_type
 * @property array<string, mixed> $payload
 */
#[Table(name: 'domain_event_outbox')]
final class DomainEventOutbox extends Model
{
    use BelongsToSchool, HasUuids;

    /** @use HasFactory<DomainEventOutboxFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'array', 'schema_version' => 'integer', 'attempts' => 'integer', 'occurred_at' => 'immutable_datetime', 'next_attempt_at' => 'immutable_datetime', 'claimed_at' => 'immutable_datetime', 'delivered_at' => 'immutable_datetime', 'acknowledged_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): DomainEventOutboxFactory
    {
        return DomainEventOutboxFactory::new();
    }
}
