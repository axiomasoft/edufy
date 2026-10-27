<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Reporting;

use Carbon\CarbonImmutable;
use Contingent\Contracts\ContingentSourceCheckpoints as SourceCheckpoints;
use Contingent\Domain\Models\ReportingSourceObservation;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use InvalidArgumentException;
use LengthException;

/** School/class enrollment and employment evidence for an exact bounded reporting interval. */
final readonly class ContingentSourceCheckpoints implements SourceCheckpoints
{
    public function __construct(private TenantContext $tenant) {}

    public function observe(string $schoolId, string $from, string $to, int $rowLimit = 10000): array
    {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        foreach ([$from, $to] as $day) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || ! CarbonImmutable::canBeCreatedFromFormat($day, 'Y-m-d')
                || CarbonImmutable::parse($day, 'UTC')->toDateString() !== $day) {
                throw new InvalidArgumentException('Valid YYYY-MM-DD dates are required.');
            }
        }
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= 366 || $rowLimit < 1 || $rowLimit > 10000) {
            throw new InvalidArgumentException('An ordered interval of at most 366 days and row limit between 1 and 10000 are required.');
        }
        $rows = [];
        $school = SchoolEnrollment::query()->where('school_id', $schoolId)->where('enrolled_at', '<=', $to)
            ->select(['id', 'student_id', 'enrolled_at', 'left_at', 'entry_basis', 'exit_basis']);
        $classes = StudentEnrollment::query()->where('school_id', $schoolId)->where('enrolled_at', '<=', $to)
            ->select(['id', 'student_id', 'class_id', 'enrolled_at', 'left_at']);
        $staff = SchoolStaff::query()->where('school_id', $schoolId)->select(['id', 'hired_at', 'fired_at']);
        // Disjoint branches preserve the tenant guard's unambiguous school predicate without OR/UNION.
        $queries = [
            'school_enrollments' => [(clone $school)->whereNull('left_at'), (clone $school)->where('left_at', '>=', $from)],
            'class_enrollments' => [(clone $classes)->whereNull('left_at'), (clone $classes)->where('left_at', '>=', $from)],
            'staff' => [],
        ];
        // Undated staff is evidence of a gap, never proof of zero historical employment.
        foreach ([(clone $staff)->whereNull('hired_at'), (clone $staff)->where('hired_at', '<=', $to)] as $hired) {
            $queries['staff'][] = (clone $hired)->whereNull('fired_at');
            $queries['staff'][] = (clone $hired)->where('fired_at', '>=', $from);
        }
        foreach ($queries as $name => $branches) {
            $rows[$name] = [];
            foreach ($branches as $query) {
                $remaining = $rowLimit - count($rows[$name]);
                $rows[$name] = array_merge($rows[$name], $query->orderBy('id')->limit($remaining + 1)->get()->map->getAttributes()->all());
                if (count($rows[$name]) > $rowLimit) {
                    throw new LengthException('Contingent observation exceeds its row limit; no checkpoint was recorded.');
                }
            }
            usort($rows[$name], static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        }
        $gaps = ['verified_opening_baseline_missing', 'authoritative_change_frontier_missing'];
        if (array_any($rows['staff'], static fn (array $row): bool => $row['hired_at'] === null)) {
            $gaps[] = 'undated_employment';
        }
        $revision = 'sha256:'.hash('sha256', json_encode(['contingent.counts/1', $schoolId, $from, $to, $rows], JSON_THROW_ON_ERROR));

        return ReportingSourceObservation::query()->firstOrCreate(
            ['school_id' => $schoolId, 'period_from' => $from, 'period_to' => $to, 'source_revision' => $revision],
            ['completeness' => 'partial', 'row_counts' => array_map(count(...), $rows), 'gaps' => $gaps, 'observed_at' => now('UTC')],
        )->only(['school_id', 'period_from', 'period_to', 'source_revision', 'completeness', 'row_counts', 'gaps']);
    }
}
