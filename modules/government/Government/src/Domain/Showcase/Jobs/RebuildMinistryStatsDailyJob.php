<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Jobs;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Support\Facades\Log;

final readonly class RebuildMinistryStatsDailyJob
{
    public function __construct(
        private LifecycleSchoolDirectory|\Closure|null $schools = null,
        private MinistryDashboardBuilder|\Closure|null $builder = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {
        GovernmentAdmission::require('government.school.daily_projection');
    }

    public function run(DateTimeImmutable $runAt, ?IncrementalWindow $window = null): int
    {
        GovernmentAdmission::require('government.school.daily_projection');
        $window ??= IncrementalWindow::nightly(runAt: $runAt);

        return $this->tenant->runPlatform(function () use ($runAt, $window): int {
            $written = 0;
            foreach ($window->dates(runAt: $runAt) as $date) {
                $day = $date->format('Y-m-d');
                foreach ($this->schools->schoolIds() as $schoolId) {
                    foreach ($this->jurisdiction->jurisdictionPairsForSchoolOn(schoolId: $schoolId, date: $day) as $pair) {
                        $changed = $this->writePair(
                            ministryId: $pair['ministry_id'],
                            schoolId: $pair['school_id'],
                            date: $date,
                        );
                        if ($changed) {
                            $written++;
                        }
                    }
                }
            }

            Log::info('government.ministry_stats_daily.completed', [
                'row_count' => $written,
                'last_recalc_at' => $runAt->format(DATE_ATOM),
                'backfill' => $window->backfill,
            ]);

            return $written;
        });
    }

    public function recalculateSchool(string $schoolId, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        GovernmentAdmission::require('government.school.daily_projection');

        return $this->tenant->runForSchool(
            schoolId: $schoolId,
            operation: function () use ($schoolId, $from, $to): int {
                $written = 0;
                $cursor = $from->setTime(hour: 0, minute: 0, second: 0);
                $end = $to->setTime(hour: 0, minute: 0, second: 0);
                while ($cursor <= $end) {
                    $day = $cursor->format('Y-m-d');
                    foreach ($this->jurisdiction->jurisdictionPairsForSchoolOn(schoolId: $schoolId, date: $day) as $pair) {
                        if ($this->writePair(ministryId: $pair['ministry_id'], schoolId: $schoolId, date: $cursor)) {
                            $written++;
                        }
                    }
                    $cursor = $cursor->modify('+1 day');
                }

                return $written;
            },
        );
    }

    private function writePair(string $ministryId, string $schoolId, DateTimeImmutable $date): bool
    {
        $payload = $this->builder->buildRow(ministryId: $ministryId, schoolId: $schoolId, date: $date);
        if ($payload === null) {
            return false;
        }

        $statsDate = $payload['date'] ?? null;
        if (! is_string($statsDate)) {
            return false;
        }

        $existing = GovMinistrySchoolStatsDaily::query()
            ->where(column: 'ministry_id', operator: '=', value: $ministryId)
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereDate(column: 'date', operator: '=', value: $statsDate)
            ->first();

        $values = [
            'attendance_rate' => $payload['attendance_rate'],
            'avg_mark' => $payload['avg_mark'],
            'students_active_count' => $payload['students_active_count'],
            'students_active_by_class' => $payload['students_active_by_class'],
            'classes_count' => $payload['classes_count'],
            'staff_active_count' => $payload['staff_active_count'],
            'updated_at' => now('UTC'),
        ];

        if ($existing !== null && $this->samePayload(existing: $existing, values: $values)) {
            return false;
        }

        GovMinistrySchoolStatsDaily::query()->updateOrCreate(
            attributes: [
                'ministry_id' => $ministryId,
                'school_id' => $schoolId,
                'date' => $payload['date'],
            ],
            values: $values,
        );

        return true;
    }

    /** @param array<string, mixed> $values */
    private function samePayload(GovMinistrySchoolStatsDaily $existing, array $values): bool
    {
        $attendanceRate = $values['attendance_rate'] ?? null;
        $avgMark = $values['avg_mark'] ?? null;

        return (string) $existing->attendance_rate === (is_scalar($attendanceRate) ? (string) $attendanceRate : '')
            && (string) $existing->avg_mark === (is_scalar($avgMark) ? (string) $avgMark : '')
            && $existing->students_active_count === $values['students_active_count']
            && $existing->classes_count === $values['classes_count']
            && $existing->staff_active_count === $values['staff_active_count']
            && $existing->students_active_by_class === $values['students_active_by_class'];
    }
}
