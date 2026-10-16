<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Jobs;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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

    public const string KIND = 'daily_stats';

    /**
     * C2.2: one durable generation per run. A killed run resumes its own building generation (its window, its
     * checkpoint) instead of starting over; each school is a bounded chunk whose rows and checkpoint commit together;
     * school facts are fetched before the chunk transaction (no remote read inside a DB lock). Rows are invisible until
     * the generation is marked complete, which is the single switch statement.
     */
    public function run(DateTimeImmutable $runAt, ?IncrementalWindow $window = null): int
    {
        GovernmentAdmission::require('government.school.daily_projection');
        $window ??= IncrementalWindow::nightly(runAt: $runAt);

        return $this->tenant()->runFor(TenantKey::platform(), function () use ($runAt, $window): int {
            $generation = $this->claim($runAt, $window);
            $after = $generation->checkpoint['last_school'] ?? null;
            $schools = $this->schools()->schoolIds();
            sort($schools, SORT_STRING);
            $written = 0;
            foreach ($schools as $schoolId) {
                if (is_string($after) && strcmp($schoolId, $after) <= 0) {
                    continue;
                }
                try {
                    $rows = $this->tenant()->runFor(new TenantKey('school', $schoolId), fn (): array => $this->rowsFor($schoolId, $generation->window_from, $generation->window_to));
                } catch (Throwable $e) {
                    $generation->update(['last_error' => mb_substr($e::class.': '.$e->getMessage(), 0, 200)]);
                    throw $e;
                }
                DB::transaction(function () use ($rows, $generation, $schoolId): void {
                    $this->tenant()->runFor(new TenantKey('school', $schoolId), function () use ($rows, $generation, $schoolId): void {
                        foreach ($rows as $row) {
                            GovMinistrySchoolStatsDaily::query()->where((new GovMinistrySchoolStatsDaily)->qualifyColumn('school_id'), $schoolId)->updateOrCreate(
                                ['generation_id' => $generation->id, 'ministry_id' => $row['ministry_id'], 'school_id' => $schoolId, 'date' => $row['date']],
                                $row['values'],
                            );
                        }
                    });
                    $generation->update(['checkpoint' => ['last_school' => $schoolId]]);
                });
                $written += count($rows);
            }
            $generation->update(['status' => 'complete', 'completed_at' => now('UTC'), 'last_error' => null]);

            Log::info('government.ministry_stats_daily.completed', [
                'generation_id' => $generation->id,
                'row_count' => $written,
                'last_recalc_at' => $runAt->format(DATE_ATOM),
                'backfill' => $window->backfill,
            ]);

            return $written;
        });
    }

    /** One school, bounded window: rows and their (already complete) generation commit in one transaction. */
    public function recalculateSchool(string $schoolId, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        GovernmentAdmission::require('government.school.daily_projection');
        $fromDay = CarbonImmutable::instance($from)->startOfDay();
        $toDay = CarbonImmutable::instance($to)->startOfDay();
        $rows = $this->tenant()->runFor(new TenantKey('school', $schoolId), fn (): array => $this->rowsFor($schoolId, $fromDay, $toDay));

        return $this->tenant()->runFor(TenantKey::platform(), fn (): int => DB::transaction(function () use ($rows, $schoolId, $fromDay, $toDay): int {
            $generation = GovProjectionGeneration::query()->create(['kind' => self::KIND.':school', 'status' => 'complete', 'window_from' => $fromDay->toDateString(),
                'window_to' => $toDay->toDateString(), 'high_water_mark' => now('UTC'), 'checkpoint' => ['last_school' => $schoolId], 'completed_at' => now('UTC')]);
            $this->tenant()->runFor(new TenantKey('school', $schoolId), function () use ($rows, $generation, $schoolId): void {
                foreach ($rows as $row) {
                    GovMinistrySchoolStatsDaily::query()->create(['generation_id' => $generation->id, 'ministry_id' => $row['ministry_id'],
                        'school_id' => $schoolId, 'date' => $row['date'], ...$row['values']]);
                }
            });

            return count($rows);
        }));
    }

    private function claim(DateTimeImmutable $runAt, IncrementalWindow $window): GovProjectionGeneration
    {
        return DB::transaction(function () use ($runAt, $window): GovProjectionGeneration {
            $open = GovProjectionGeneration::query()->where('kind', self::KIND)->where('status', 'building')->lockForUpdate()->first();
            if ($open === null) {
                $days = array_map(static fn (DateTimeImmutable $d): string => $d->format('Y-m-d'), $window->dates(runAt: $runAt));
                sort($days);
                if ($days === []) {
                    throw new \LogicException('Empty rebuild window.');
                }
                $open = GovProjectionGeneration::query()->create(['kind' => self::KIND, 'status' => 'building', 'window_from' => $days[0],
                    'window_to' => $days[count($days) - 1], 'high_water_mark' => $runAt->format(DATE_ATOM), 'checkpoint' => null, 'attempts' => 0]);
            }
            $open->increment('attempts');

            return $open;
        });
    }

    /** @return list<array{ministry_id: string, date: string, values: array<string, mixed>}> */
    private function rowsFor(string $schoolId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        for ($cursor = $from; $cursor <= $to; $cursor = $cursor->addDay()) {
            $day = $cursor->toDateString();
            foreach ($this->jurisdiction()->jurisdictionPairsForSchoolOn(schoolId: $schoolId, date: $day) as $pair) {
                $payload = $this->builder()->buildRow(ministryId: $pair['ministry_id'], schoolId: $schoolId, date: $cursor->toDateTimeImmutable());
                if ($payload === null || ! is_string($payload['date'] ?? null)) {
                    continue;
                }
                $rows[] = ['ministry_id' => $pair['ministry_id'], 'date' => $payload['date'], 'values' => [
                    'attendance_rate' => $payload['attendance_rate'],
                    'avg_mark' => $payload['avg_mark'],
                    'students_active_count' => $payload['students_active_count'],
                    'students_active_by_class' => $payload['students_active_by_class'],
                    'classes_count' => $payload['classes_count'],
                    'staff_active_count' => $payload['staff_active_count'],
                    'source_provenance' => $payload['source_provenance'],
                ]];
            }
        }

        return $rows;
    }

    private function schools(): LifecycleSchoolDirectory
    {
        return GovernmentAdmission::resolve($this->schools, LifecycleSchoolDirectory::class);
    }

    private function builder(): MinistryDashboardBuilder
    {
        return GovernmentAdmission::resolve($this->builder, MinistryDashboardBuilder::class);
    }

    private function jurisdiction(): JurisdictionFilter
    {
        return GovernmentAdmission::resolve($this->jurisdiction, JurisdictionFilter::class);
    }

    private function tenant(): TenantContext
    {
        return GovernmentAdmission::resolve($this->tenant, TenantContext::class);
    }
}
