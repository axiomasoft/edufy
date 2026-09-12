<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Platform\Contracts\TenantContext;

final readonly class BelongsToSchoolScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // Резолюция scoped-зависимости здесь: модель и её scope живут дольше одного job.
        $tenant = app(TenantContext::class);
        $school = $tenant->schoolId();
        $builder->where(column: $model->qualifyColumn('school_id'), operator: '=', value: $school);
        $builder->getQuery()->beforeQuery(function () use ($tenant, $school): void {
            $tenant->assertSchool($school);
        });
    }
}
