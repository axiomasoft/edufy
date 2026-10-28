<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Government;

use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Contracts\GovernmentSchoolFactsFeed;
use Analytics\Domain\Government\CellSuppression;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Journal\Contracts\SchoolAttestationCountsReader;
use LogicException;

/**
 * Wraps the school-local reader with suppression and provenance.
 * A calendar boundary or projection timestamp does not prove source coverage. Until the owner has an attested
 * history-coverage mechanism, existing source rows are partial and absent daily projections are missing.
 * Statutory cells retain their explicit no-PII suppression policy; unknown history never authorizes a complete export.
 * Revision = sha256 of the canonical facts, so an unchanged recomputation keeps its revision.
 */
final readonly class GovernmentSchoolFactsFeedReader implements GovernmentSchoolFactsFeed
{
    public function __construct(private GovernmentSchoolFacts $facts, private SchoolAttestationCountsReader $attestation) {}

    public function daily(string $schoolId, string $day, int $minCell): array
    {
        $raw = $this->facts->dailyFacts($schoolId, $day);
        $row = SchoolAnalyticsDaily::query()->where('school_id', $schoolId)->whereDate('date', $day)->first(['updated_at']);
        $asOf = $row?->updated_at === null ? null : CarbonImmutable::parse($row->updated_at)->utc();
        $completeness = $asOf === null ? 'missing' : 'partial';
        $byClass = $raw['students_active_by_class'];
        $suppressed = CellSuppression::apply(array_sum($byClass), $byClass, $minCell);
        $facts = [
            'attendance_rate' => $suppressed['rates_suppressed'] || $raw['attendance_rate'] === null ? null : (string) $raw['attendance_rate'],
            'avg_mark' => $suppressed['rates_suppressed'] || $raw['avg_mark'] === null ? null : (string) $raw['avg_mark'],
            'students_active_count' => $suppressed['total'],
            'students_active_by_class' => $suppressed['segments'],
            'classes_count' => $raw['classes_count'],
            'staff_active_count' => $raw['staff_active_count'],
        ];

        return $this->envelope($schoolId, $day, $day, 'daily_dashboard', $facts, $asOf, $completeness, $minCell, $suppressed['cells']);
    }

    public function academicYear(string $schoolId, string $date): array
    {
        $year = $this->facts->academicYearOn($schoolId, $date);

        return $this->envelope($schoolId, $date, $date, 'academic_year', $year, CarbonImmutable::now('UTC'), $year === null ? 'missing' : 'complete', null, []);
    }

    public function contingent(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        return $this->envelope($schoolId, $yearStart, $snapshotDate, 'contingent_counts', $this->facts->contingentCounts($schoolId, $snapshotDate, $yearStart),
            CarbonImmutable::now('UTC'), 'partial', null, []);
    }

    public function report(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        $year = $this->facts->academicYearOn($schoolId, $snapshotDate);
        if (($year['id'] ?? null) !== $academicYearId || ($year['starts_on'] ?? null) !== $yearStart) {
            throw new LogicException('Report facts do not belong to the requested academic year.');
        }
        $facts = [...$this->facts->reportCounts($schoolId, $academicYearId, $snapshotDate, $yearStart),
            ...$this->attestation->counts($schoolId, $academicYearId, $yearStart, $snapshotDate)];

        return $this->envelope($schoolId, $yearStart, $snapshotDate, 'report_counts', $facts,
            CarbonImmutable::now('UTC'), 'partial', null, []);
    }

    /**
     * @param  array<string, mixed>|null  $facts
     * @param  list<string>  $cells
     * @return array{facts: mixed, meta: array<string, mixed>}
     */
    private function envelope(string $schoolId, string $from, string $to, string $form, ?array $facts, ?CarbonImmutable $asOf, string $completeness, ?int $minCell, array $cells): array
    {
        $computedAt = CarbonImmutable::now('UTC');

        return ['facts' => $facts, 'meta' => [
            'school_id' => $schoolId,
            'period' => ['from' => $from, 'to' => $to],
            'form' => $form,
            'source_version' => self::SOURCE_VERSION,
            'as_of' => $asOf?->format(DateTimeInterface::RFC3339_EXTENDED),
            'computed_at' => $computedAt->format(DateTimeInterface::RFC3339_EXTENDED),
            'completeness' => $completeness,
            'revision' => 'sha256:'.hash('sha256', json_encode(self::canonical($facts), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)),
            'generation' => $asOf === null ? 0 : (int) $asOf->getPreciseTimestamp(3),
            'suppression' => ['min_cell' => $minCell, 'cells' => $cells],
        ]];
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
