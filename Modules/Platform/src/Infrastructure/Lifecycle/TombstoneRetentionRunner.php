<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\RetentionHoldFacts;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class TombstoneRetentionRunner
{
    public function __construct(
        private RetentionDays $retention,
        private TenantContext $tenant,
        private RetentionHoldFacts $guard,
        private LifecycleSchoolDirectory $schools,
    ) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $clearColumns
     */
    public function purge(
        string $modelClass,
        string $settingKey,
        array $clearColumns,
        CarbonImmutable $at,
        ?callable $extraFilter = null,
    ): RetentionResult {
        $result = new RetentionResult;
        if ($this->tenant->isPlatform()) {
            foreach ($this->schoolIds(modelClass: $modelClass) as $schoolId) {
                /** @var RetentionResult $schoolResult */
                $schoolResult = $this->tenant->runForSchool(
                    schoolId: $schoolId,
                    operation: fn () => $this->purgeScope(
                        modelClass: $modelClass,
                        settingKey: $settingKey,
                        clearColumns: $clearColumns,
                        at: $at,
                        extraFilter: $extraFilter,
                    ),
                );
                $result->candidates += $schoolResult->candidates;
                $result->purged += $schoolResult->purged;
                foreach ($schoolResult->skipped as $reason => $count) {
                    $result->skipped[$reason] = ($result->skipped[$reason] ?? 0) + $count;
                }
            }
        }

        $scopeResult = $this->purgeScope(
            modelClass: $modelClass,
            settingKey: $settingKey,
            clearColumns: $clearColumns,
            at: $at,
            extraFilter: $extraFilter,
        );
        $result->candidates += $scopeResult->candidates;
        $result->purged += $scopeResult->purged;
        foreach ($scopeResult->skipped as $reason => $count) {
            $result->skipped[$reason] = ($result->skipped[$reason] ?? 0) + $count;
        }

        return $result;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $clearColumns
     */
    private function purgeScope(
        string $modelClass,
        string $settingKey,
        array $clearColumns,
        CarbonImmutable $at,
        ?callable $extraFilter,
    ): RetentionResult {
        $result = new RetentionResult;
        $days = DB::transaction(callback: fn () => $this->retention->days(key: $settingKey));
        $query = $modelClass::query()->where('created_at', '<', $at->subDays($days));
        if ($extraFilter !== null) {
            $extraFilter($query);
        }

        $keyName = (new $modelClass)->getKeyName();
        foreach ($query->orderBy($keyName)->lazyById(500, column: $keyName) as $candidate) {
            $result->candidates++;
            $key = $candidate->getKey();
            if (! is_string($key) && ! is_int($key)) {
                continue;
            }
            $rowId = (string) $key;
            $reason = $this->guard->skipReason(modelClass: $modelClass, rowId: $rowId);
            if ($reason !== null) {
                $result->skip(reason: $reason);

                continue;
            }

            $updates = [];
            foreach ($clearColumns as $column) {
                $updates[$column] = null;
            }
            if ($updates !== []) {
                $modelClass::query()->whereKey($key)->update($updates);
            }
            $result->purged++;
        }

        return $result;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return \Generator<int, string>
     */
    private function schoolIds(string $modelClass): \Generator
    {
        $model = new $modelClass;
        if (! DB::getSchemaBuilder()->hasColumn($model->getTable(), 'school_id')) {
            return;
        }

        foreach ($this->schools->schoolIds() as $schoolId) {
            yield $schoolId;
        }
    }
}
