<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * C1.1: read model of the school's own transactional outbox (carrier_outbox, edufy/outbox) for assertions. The school
 * no longer writes Platform's domain_event_outbox; its events leave through its own carrier (B1).
 *
 * @property string $name
 * @property array<string, mixed> $payload
 */
final class OutboxEvent extends Model
{
    use HasUuids;

    protected $table = 'carrier_outbox';

    protected $guarded = [];

    protected $casts = ['payload' => 'array', 'occurred_at' => 'immutable_datetime'];
}
