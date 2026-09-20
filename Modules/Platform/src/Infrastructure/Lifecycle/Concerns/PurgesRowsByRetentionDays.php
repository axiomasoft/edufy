<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Platform\Contracts\RetentionResult;

trait PurgesRowsByRetentionDays
{
    /** @param class-string<Model> $modelClass @param (callable(QueryBuilder): void)|null $extraFilter */
    protected function purgeRows(
        string $modelClass,
        int $days,
        CarbonImmutable $at,
        string $timestampColumn = 'created_at',
        ?callable $extraFilter = null,
    ): RetentionResult {
        $result = new RetentionResult;
        $cutoff = $at->subDays($days);
        $query = $modelClass::query()->toBase()->where(column: $timestampColumn, operator: '<', value: $cutoff);
        if ($extraFilter !== null) {
            $extraFilter($query);
        }
        $result->candidates = (clone $query)->count();
        $result->purged = $query->delete();

        return $result;
    }
}
