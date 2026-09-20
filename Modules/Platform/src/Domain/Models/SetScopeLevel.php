<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Database\Factories\SetScopeLevelFactory;

/**
 * @property string $key
 * @property string|null $carrier_table
 * @property int $precedence
 * @property list<string> $resolvers
 */
#[Table(name: 'set_scope_levels')]
final class SetScopeLevel extends Model
{
    /** @use HasFactory<SetScopeLevelFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['precedence' => 'integer', 'resolvers' => 'array', 'is_active' => 'boolean', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): SetScopeLevelFactory
    {
        return SetScopeLevelFactory::new();
    }
}
