<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string|null $school_id
 *
 * @phpstan-require-extends Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new BelongsToTenantScope);
        static::saving(function (self $model): void {
            $tenant = app(TenantContext::class);
            TenantKey::assertColumn($tenant, $model->school_id);

            if ($model->exists) {
                self::assertColumnAttribute($tenant, $model->getRawOriginal('school_id'));
            }
        });
        static::deleting(function (self $model): void {
            self::assertColumnAttribute(app(TenantContext::class), $model->getRawOriginal('school_id'));
        });
    }

    /**
     * @param  array<int, string>|string  $with
     */
    public function fresh($with = []): ?static
    {
        return $this->exists ? static::query()->whereKey($this->getKey())->with($with)->first() : null;
    }

    public function refresh(): static
    {
        if (! $this->exists) {
            return $this;
        }
        $fresh = static::query()->whereKey($this->getKey())->firstOrFail();
        $this->setRawAttributes($fresh->getAttributes());
        $this->load(array_keys($this->getRelations()));
        $this->syncOriginal();

        return $this;
    }

    public function newEloquentBuilder($query)
    {
        return new TenantQueryBuilder($query);
    }

    private static function assertColumnAttribute(TenantContext $tenant, mixed $columnId): void
    {
        TenantKey::assertColumn($tenant, $columnId);
    }
}
