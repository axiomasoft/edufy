<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Services;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Domain\Models\SchoolMinistryHistory;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Active history row for a date (inv. 84) — history table only, no denorm, no JOIN.
 */
final class JurisdictionFilter
{
    public function __construct(private TenantContext $tenant) {}

    public bool $strictInnerJoin = true;

    public function schoolInMinistryOn(string $ministryId, string $schoolId, string $date): bool
    {
        return $this->withSchoolContext(
            schoolId: $schoolId,
            operation: function () use ($ministryId, $schoolId, $date): bool {
                if (! $this->strictInnerJoin) {
                    return SchoolMinistryHistory::query()
                        ->where(column: 'school_id', operator: '=', value: $schoolId)
                        ->exists();
                }

                $base = SchoolMinistryHistory::query()
                    ->where(column: 'school_id', operator: '=', value: $schoolId)
                    ->where(column: 'ministry_id', operator: '=', value: $ministryId)
                    ->where(column: 'valid_from', operator: '<=', value: $date);

                if ((clone $base)->whereNull(columns: 'valid_to')->exists()) {
                    return true;
                }

                return (clone $base)->where(column: 'valid_to', operator: '>', value: $date)->exists();
            },
        );
    }

    /**
     * @return list<array{ministry_id: string, school_id: string}>
     */
    public function jurisdictionPairsForSchoolOn(string $schoolId, string $date): array
    {
        return $this->withSchoolContext(
            schoolId: $schoolId,
            operation: function () use ($schoolId, $date): array {
                $open = $this->historyBaseQuery(date: $date, schoolId: $schoolId)->whereNull(columns: 'valid_to')->get(['ministry_id', 'school_id']);
                $closed = $this->historyBaseQuery(date: $date, schoolId: $schoolId)->where(column: 'valid_to', operator: '>', value: $date)->get(['ministry_id', 'school_id']);

                $pairs = [];
                foreach ($open->concat($closed) as $row) {
                    $pairs[$row->ministry_id.':'.$row->school_id] = [
                        'ministry_id' => $row->ministry_id,
                        'school_id' => $row->school_id,
                    ];
                }

                return array_values($pairs);
            },
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function withSchoolContext(string $schoolId, callable $operation): mixed
    {
        $current = null;
        try {
            $current = $this->tenant->key()->storedId();
        } catch (LogicException) {
        }

        if ($current === $schoolId) {
            return $operation();
        }

        return $this->tenant->runFor(new TenantKey('school', $schoolId), $operation);
    }

    /** @return Builder<SchoolMinistryHistory> */
    private function historyBaseQuery(string $date, string $schoolId): Builder
    {
        return SchoolMinistryHistory::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'valid_from', operator: '<=', value: $date);
    }
}
