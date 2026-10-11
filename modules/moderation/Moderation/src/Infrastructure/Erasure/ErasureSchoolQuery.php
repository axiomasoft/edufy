<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Erasure;

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A2.4: local copy of the stateless platform helper (kernel TenantContext only); disposition local. */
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
