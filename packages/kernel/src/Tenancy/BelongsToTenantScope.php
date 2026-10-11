<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** @implements Scope<Model> */
final readonly class BelongsToTenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // Резолюция scoped-зависимости здесь: модель и её scope живут дольше одного job.
        $tenant = app(TenantContext::class);
        $columnId = $tenant->key()->storedId();
        $builder->where(function (Builder $query) use ($model, $columnId): void {
            $query->where(column: $model->qualifyColumn('school_id'), operator: '=', value: $columnId);

            if ($columnId !== null && method_exists($model, 'allowsPlatformSchoolRows') && $model->allowsPlatformSchoolRows()) {
                $query->orWhereNull($model->qualifyColumn('school_id'));
            }
        });
        $builder->getQuery()->beforeQuery(function () use ($tenant, $columnId): void {
            TenantKey::assertColumn($tenant, $columnId);
        });
    }
}
