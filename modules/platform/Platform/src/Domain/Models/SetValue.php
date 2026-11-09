<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Database\Factories\SetValueFactory;
use Platform\Domain\Settings\SettingsJsonCast;

/**
 * @property string $id
 * @property string $definition_key
 * @property string $scope_level
 * @property string|null $scope_type
 * @property string|null $scope_id
 * @property mixed $value
 * @property string|null $updated_by
 * @property int $schema_version
 * @property int $revision
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'set_values')]
final class SetValue extends Model
{
    /** @use HasFactory<SetValueFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => SettingsJsonCast::class, 'revision' => 'integer', 'schema_version' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::addGlobalScope('platform_values', function (Builder $builder): void {
            if (! app(TenantContext::class)->isPlatform()) {
                throw new LogicException('Чтение школьных настроек выполняется через SettingsPort.');
            }
            $builder->whereNull('scope_id');
        });
    }

    public function save(array $options = [])
    {
        throw new LogicException('Настройки записываются только через SettingsPort.');
    }

    public function delete()
    {
        throw new LogicException('Настройки записываются только через SettingsPort.');
    }

    protected static function newFactory(): SetValueFactory
    {
        return SetValueFactory::new();
    }
}
