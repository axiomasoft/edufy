<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Database\Factories\SetDefinitionFactory;
use Platform\Domain\Settings\SettingsJsonCast;

/**
 * @property string $key
 * @property string $category
 * @property string $value_type
 * @property mixed $default_value
 * @property array<string, mixed>|null $constraints
 * @property list<string> $scope_levels
 * @property array<string, mixed>|null $value_schema
 * @property int $schema_version
 * @property string|null $catalog_hash
 * @property string $resolution
 * @property string|null $minimum_key
 * @property string $freshness
 */
#[Table(name: 'set_definitions')]
final class SetDefinition extends Model
{
    /** @use HasFactory<SetDefinitionFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['default_value' => SettingsJsonCast::class, 'constraints' => 'array', 'value_schema' => 'array', 'schema_version' => 'integer', 'scope_levels' => 'array', 'is_active' => 'boolean', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): SetDefinitionFactory
    {
        return SetDefinitionFactory::new();
    }
}
