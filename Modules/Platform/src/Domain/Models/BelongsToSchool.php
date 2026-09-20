<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\TenantContext;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;

/**
 * @property string|null $school_id
 *
 * @phpstan-require-extends Model
 */
trait BelongsToSchool
{
    public static function bootBelongsToSchool(): void
    {
        static::addGlobalScope(new BelongsToSchoolScope);
        static::saving(function (self $model): void {
            $tenant = app(TenantContext::class);
            $tenant->assertSchool($model->school_id);

            if ($model->exists) {
                self::assertSchoolAttribute($tenant, $model->getRawOriginal('school_id'));
            }
        });
        static::deleting(function (self $model): void {
            self::assertSchoolAttribute(app(TenantContext::class), $model->getRawOriginal('school_id'));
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

    /** @return SchoolQueryBuilder<static> */
    public function newEloquentBuilder($query): SchoolQueryBuilder
    {
        /** @var SchoolQueryBuilder<static> $builder */
        $builder = new SchoolQueryBuilder($query);

        return $builder;
    }

    private static function assertSchoolAttribute(TenantContext $tenant, mixed $schoolId): void
    {
        if ($schoolId !== null && ! is_string($schoolId)) {
            throw new \LogicException('school_id должен быть uuid-строкой или null.');
        }

        $tenant->assertSchool($schoolId);
    }
}
