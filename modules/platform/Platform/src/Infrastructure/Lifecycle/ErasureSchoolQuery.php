<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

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
        $schoolId = app(TenantContext::class)->key()->storedId();

        /** @var Builder<TModel> $query */
        $query = $modelClass::query();
        $schoolColumn = $query->getModel()->qualifyColumn('school_id');

        return $schoolId === null
            ? $query->whereNull($schoolColumn)
            : $query->where($schoolColumn, $schoolId);
    }
}
