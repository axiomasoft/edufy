<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Reporting;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use InvalidArgumentException;
use Journal\Contracts\JournalSourceCheckpoints as SourceCheckpoints;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\ReportingSourceObservation;
use LengthException;

/** Explicit, bounded collection; no subscriptions, source writes or completeness promotion. */
final readonly class JournalSourceCheckpoints implements SourceCheckpoints
{
    public function __construct(private TenantContext $tenant) {}

    public function observe(string $schoolId, string $day, int $rowLimit = 10000): array
    {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || ! CarbonImmutable::canBeCreatedFromFormat($day, 'Y-m-d')
            || CarbonImmutable::parse($day, 'UTC')->toDateString() !== $day || $rowLimit < 1 || $rowLimit > 10000) {
            throw new InvalidArgumentException('A valid day and row limit between 1 and 10000 are required.');
        }
        $rows = [];
        $queries = [
            'attendance' => Attendance::query()->where('school_id', $schoolId)->whereDate('date', $day)
                ->select(['id', 'student_id', 'class_session_id', 'date', 'status']),
            'marks' => Mark::query()->where('school_id', $schoolId)->whereDate('created_at', $day)->whereNotNull('numeric_value')
                ->select(['id', 'numeric_value', 'created_at']),
        ];
        foreach ($queries as $name => $query) {
            $rows[$name] = $query->orderBy('id')->limit($rowLimit + 1)->get()->map->getAttributes()->all();
            if (count($rows[$name]) > $rowLimit) {
                throw new LengthException('Journal observation exceeds its row limit; no checkpoint was recorded.');
            }
        }
        $revision = 'sha256:'.hash('sha256', json_encode(['journal.daily/1', $schoolId, $day, $rows], JSON_THROW_ON_ERROR));

        return ReportingSourceObservation::query()->firstOrCreate(
            ['school_id' => $schoolId, 'period_from' => $day, 'period_to' => $day, 'source_revision' => $revision],
            ['completeness' => 'partial', 'row_counts' => array_map(count(...), $rows),
                'gaps' => ['authoritative_daily_closure_missing'], 'observed_at' => now('UTC')],
        )->only(['school_id', 'period_from', 'period_to', 'source_revision', 'completeness', 'row_counts', 'gaps']);
    }
}
