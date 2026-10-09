<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Database\Factories\DomainEventInboxFactory;

#[Table(name: 'domain_event_inbox')]
final class DomainEventInbox extends Model
{
    /** @use HasFactory<DomainEventInboxFactory> */
    use HasFactory;

    use HasUuids;

    const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['processed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): DomainEventInboxFactory
    {
        return DomainEventInboxFactory::new();
    }
}
