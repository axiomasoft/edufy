<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\TenantContext;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;

final readonly class ErasureSchoolQuery
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return Builder<TModel>
     */
    public static function scoped(string $modelClass): Builder
    {
        $schoolId = app(TenantContext::class)->schoolId();

        /** @var Builder<TModel> $query */
        $query = $modelClass::withoutGlobalScope(BelongsToSchoolScope::class);
        $schoolColumn = $query->getModel()->qualifyColumn('school_id');

        return $schoolId === null
            ? $query->whereNull($schoolColumn)
            : $query->where($schoolColumn, $schoolId);
    }
}
