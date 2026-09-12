<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Database\Factories\SetDefinitionFactory;

#[Table(name: 'set_definitions')]
final class SetDefinition extends Model
{
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['default_value' => 'json', 'constraints' => 'array', 'scope_levels' => 'array', 'is_active' => 'boolean', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): SetDefinitionFactory
    {
        return SetDefinitionFactory::new();
    }
}
