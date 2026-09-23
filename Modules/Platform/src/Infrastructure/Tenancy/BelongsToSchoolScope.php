<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Platform\Contracts\TenantContext;

/** @implements Scope<Model> */
final readonly class BelongsToSchoolScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // Резолюция scoped-зависимости здесь: модель и её scope живут дольше одного job.
        $tenant = app(TenantContext::class);
        $schoolId = $tenant->schoolId();
        $builder->where(function (Builder $query) use ($model, $schoolId): void {
            $query->where(column: $model->qualifyColumn('school_id'), operator: '=', value: $schoolId);

            if ($schoolId !== null && method_exists($model, 'allowsPlatformSchoolRows') && $model->allowsPlatformSchoolRows()) {
                $query->orWhereNull($model->qualifyColumn('school_id'));
            }
        });
        $builder->getQuery()->beforeQuery(function () use ($tenant, $schoolId): void {
            $tenant->assertSchool($schoolId);
        });
    }
}
