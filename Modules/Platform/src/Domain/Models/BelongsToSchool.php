<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Platform\Contracts\TenantContext;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;

trait BelongsToSchool
{
    public static function bootBelongsToSchool(): void
    {
        static::addGlobalScope(new BelongsToSchoolScope);
        static::saving(function ($model): void {
            $tenant = app(TenantContext::class);
            $tenant->assertSchool($model->school_id);

            if ($model->exists) {
                $tenant->assertSchool($model->getRawOriginal('school_id'));
            }
        });
        static::deleting(function ($model): void {
            app(TenantContext::class)->assertSchool($model->getRawOriginal('school_id'));
        });
    }

    public function fresh($with = [])
    {
        return $this->exists ? static::query()->whereKey($this->getKey())->with($with)->first() : null;
    }

    public function refresh()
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
}
