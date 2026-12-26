<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Jobs;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovProjectionPublication;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class RebuildMinistryStatsDailyJob
{
    public function __construct(
        private LifecycleSchoolDirectory|\Closure|null $schools = null,
        private MinistryDashboardBuilder|\Closure|null $builder = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {
        RuntimeOwnerAdmission::requireFor('government.school.daily_projection', null);
    }

    public const string KIND = 'daily_stats';

    private const int LEASE_SECONDS = 60;

    /** Production lease is 60s; GOVERNMENT_REPORTING_LEASE_SECONDS shortens it for kill/restart tests only (>= 1). */
    private static function leaseSeconds(): int
    {
        $override = getenv('GOVERNMENT_REPORTING_LEASE_SECONDS');

        return is_string($override) && preg_match('/^[0-9]+$/', $override) === 1 && (int) $override >= 1 ? (int) $override : self::LEASE_SECONDS;
    }

    /**
     * One durable generation per run. A killed run resumes its own building generation (its window, its
     * checkpoint) instead of starting over. Each school/day commits its rows and checkpoint under its current lease;
     * directory and facts reads happen outside SQL transactions. Busy claims do no work; expired claims can be taken
     * over, and the old token cannot write rows, checkpoint, errors or completion. Snapshot publication is separate.
     */
    public function run(DateTimeImmutable $runAt, ?IncrementalWindow $window = null): int
    {
        RuntimeOwnerAdmission::requireFor('government.school.daily_projection', null);
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Daily rebuild must run outside a SQL transaction.');
        }
        $window ??= IncrementalWindow::nightly(runAt: $runAt);

        return $this->tenant()->runFor(TenantKey::platform(), function () use ($runAt, $window): int {
            $generation = $this->claim($runAt, $window);

            return $generation === null ? 0 : $this->build($generation);
        });
    }

    /** Production worker: claim only persisted work; commit at most one school/day per invocation. Null means idle. */
    public function workNext(): ?int
    {
        RuntimeOwnerAdmission::requireFor('government.school.daily_projection', null);
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Daily worker must run outside a SQL transaction.');
        }

        return $this->tenant()->runFor(TenantKey::platform(), function (): ?int {
            $generation = $this->claim();

            return $generation === null ? null : $this->build($generation, bounded: true);
        });
    }

    private function build(GovProjectionGeneration $generation, bool $bounded = false): int
    {
        $after = $generation->checkpoint['last_school'] ?? null;
        $written = 0;
        $stepped = false;
        try {
            $schools = $this->schoolSnapshot($generation);
            foreach ($schools as $schoolId) {
                if (is_string($after) && strcmp($schoolId, $after) <= 0) {
                    continue;
                }
                $from = $generation->window_from;
                if (($generation->checkpoint['school'] ?? null) === $schoolId) {
                    $from = CarbonImmutable::parse($generation->checkpoint['last_date'])->addDay();
                }
                for ($day = $from; $day <= $generation->window_to; $day = $day->addDay()) {
                    if ($bounded && $stepped) {
                        // Yield only after the previous school/day and its checkpoint committed together.
                        if ($this->leaseQuery($generation)->update(['lease_expires_at' => null]) !== 1) {
                            throw new DailyGenerationLeaseLost('Daily generation yield lost its lease.');
                        }

                        return $written;
                    }
                    $this->renew($generation);
                    $rows = $this->tenant()->runFor(new TenantKey('school', $schoolId), fn (): array => $this->rowsFor($schoolId, $day, $day));
                    $checkpoint = $day->equalTo($generation->window_to)
                        ? ['last_school' => $schoolId]
                        : ['last_school' => $after, 'school' => $schoolId, 'last_date' => $day->toDateString()];
                    DB::transaction(function () use ($rows, $generation, $schoolId, $checkpoint): void {
                        $this->lockLease($generation);
                        $this->tenant()->runFor(new TenantKey('school', $schoolId), function () use ($rows, $generation, $schoolId): void {
                            foreach ($rows as $row) {
                                GovMinistrySchoolStatsDaily::query()->where((new GovMinistrySchoolStatsDaily)->qualifyColumn('school_id'), $schoolId)->updateOrCreate(
                                    ['generation_id' => $generation->id, 'ministry_id' => $row['ministry_id'], 'school_id' => $schoolId, 'date' => $row['date']],
                                    $row['values'],
                                );
                            }
                        });
                        // Recheck expiry at the end; a slow chunk rolls back all its rows if it lost the lease.
                        $this->renew($generation, $checkpoint);
                    });
                    $written += count($rows);
                    $stepped = true;
                }
                $after = $schoolId;
            }
            DB::transaction(function () use ($generation, $schools): void {
                $this->lockLease($generation);
                $current = $generation->fresh();
                $expected = $schools === [] ? null : ['last_school' => $schools[array_key_last($schools)]];
                if ($current->checkpoint !== $expected) {
                    throw new \LogicException('Daily publication requires the entire intended scope checkpoint.');
                }
                $head = GovProjectionPublication::query()->whereKey(self::KIND)->lockForUpdate()->sole();
                if ($head->generation_id !== $generation->base_generation_id) {
                    throw new DailyGenerationLeaseLost('Daily publication accepted parent changed.');
                }
                if ($this->leaseQuery($generation)->update(['status' => 'complete', 'completed_at' => now('UTC'), 'published_at' => now('UTC'), 'last_error' => null, 'lease_expires_at' => null]) !== 1) {
                    throw new DailyGenerationLeaseLost('Daily generation completion lost its lease.');
                }
                // Both completion and head change roll back together. Readers pin this head once and follow only
                // its immutable parent lineage; a complete generation outside that lineage is never a candidate.
                $head->update(['generation_id' => $generation->id]);
            });
        } catch (Throwable $e) {
            // Retain the token as custody, but release only this still-live claim. Never overwrite a successor.
            $this->leaseQuery($generation)->update(['last_error' => mb_substr($e::class.': '.$e->getMessage(), 0, 200), 'lease_expires_at' => null]);
            throw $e;
        }

        Log::info('government.ministry_stats_daily.completed', [
            'generation_id' => $generation->id,
            'row_count' => $written,
            'last_recalc_at' => $generation->high_water_mark->format(DATE_ATOM),
        ]);

        return $written;
    }

    /** Admit a school-scoped replacement into the same serialized daily stream. Busy work remains pending. */
    public function recalculateSchool(string $schoolId, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        RuntimeOwnerAdmission::requireFor('government.school.daily_projection', null);
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Daily rebuild must run outside a SQL transaction.');
        }
        $fromDay = CarbonImmutable::instance($from)->startOfDay();
        $toDay = CarbonImmutable::instance($to)->startOfDay();
        if ($schoolId === '' || $fromDay > $toDay) {
            throw new \InvalidArgumentException('Daily school replacement requires a school and valid window.');
        }

        return $this->tenant()->runFor(TenantKey::platform(), function () use ($schoolId, $fromDay, $toDay): int {
            $request = GovProjectionGeneration::query()->create(['kind' => self::KIND, 'status' => 'pending',
                'scope_school_id' => $schoolId, 'window_from' => $fromDay->toDateString(), 'window_to' => $toDay->toDateString(),
                'high_water_mark' => now('UTC')]);
            $generation = $this->claim(requestId: $request->id);

            return $generation === null ? 0 : $this->build($generation);
        });
    }

    private function claim(?DateTimeImmutable $runAt = null, ?IncrementalWindow $window = null, ?string $requestId = null): ?GovProjectionGeneration
    {
        return DB::transaction(function () use ($runAt, $window, $requestId): ?GovProjectionGeneration {
            // A row lock cannot serialize creation when no building row exists yet.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:daily_stats:claim']);
            $open = GovProjectionGeneration::query()->where('kind', self::KIND)->where('status', 'building')->lockForUpdate()->first();
            if ($open === null) {
                $open = GovProjectionGeneration::query()->where('kind', self::KIND)->where('status', 'pending')->orderBy('id')->lockForUpdate()->first();
            }
            if ($open === null) {
                if ($runAt === null || $window === null) {
                    return null;
                }
                // Validate endpoints without materializing an unbounded backfill while holding the claim lock.
                $from = $window->targetDate;
                $to = $window->rangeEnd ?? $from;
                if ($to >= $runAt->setTime(0, 0)) {
                    throw new \InvalidArgumentException('Backfill cannot rewrite today or future dates.');
                }

                $open = GovProjectionGeneration::query()->create(['kind' => self::KIND, 'status' => 'building', 'window_from' => $from->format('Y-m-d'),
                    'window_to' => $to->format('Y-m-d'), 'high_water_mark' => $runAt->format(DATE_ATOM), 'checkpoint' => null, 'attempts' => 0,
                    'publication_mode' => 'replace_window', 'base_generation_id' => GovProjectionPublication::query()->whereKey(self::KIND)->sole()->generation_id]);
            }
            if ($requestId !== null && $open->id !== $requestId) {
                return null;
            }
            if ($open->publication_mode === null) {
                if ($open->status !== 'pending' || $open->checkpoint !== null || $open->school_ids_snapshot !== null) {
                    throw new \LogicException('Legacy daily progress cannot become verified publication; original membership requires owner resolution. Retain generation custody.');
                }
                $open->update(['publication_mode' => $open->scope_school_id === null ? 'replace_window' : 'replace_school_window',
                    'base_generation_id' => GovProjectionPublication::query()->whereKey(self::KIND)->sole()->generation_id]);
            }
            $claimed = GovProjectionGeneration::query()->whereKey($open->id)->whereIn('status', ['pending', 'building'])
                ->where(DB::raw("COALESCE(lease_expires_at, '-infinity'::timestamptz)"), '<=', DB::raw('clock_timestamp()'))
                ->update(['status' => 'building', 'lease_token' => (string) Str::uuid7(), 'lease_expires_at' => $this->leaseExpiry(), 'attempts' => DB::raw('attempts + 1')]);
            if ($claimed !== 1) {
                return null;
            }

            return $open->refresh();
        });
    }

    private function leaseExpiry(): Expression
    {
        return DB::raw("clock_timestamp() + interval '".self::leaseSeconds()." seconds'");
    }

    /** @return list<string> */
    private function schoolSnapshot(GovProjectionGeneration $generation): array
    {
        if ($generation->school_ids_snapshot !== null) {
            return $generation->school_ids_snapshot;
        }
        // A pre-snapshot checkpoint cannot be paired with today's directory without changing its membership.
        if ($generation->checkpoint !== null) {
            throw new \LogicException('Daily generation checkpoint has no school snapshot. Retain generation custody; original membership requires owner resolution.');
        }
        $this->renew($generation);
        $schools = [];
        // Materialize even a lazy directory completely before opening the snapshot write transaction.
        $directory = $generation->scope_school_id === null ? $this->schools()->schoolIds() : [$generation->scope_school_id];
        foreach ($directory as $school) {
            if (! is_string($school) || $school === '') {
                throw new \UnexpectedValueException('Daily school directory must contain non-empty school ids.');
            }
            $schools[] = $school;
        }
        $schools = array_values(array_unique($schools));
        sort($schools, SORT_STRING);
        DB::transaction(function () use ($generation, $schools): void {
            $this->lockLease($generation);
            if ($this->leaseQuery($generation)->whereNull('school_ids_snapshot')->update([
                'school_ids_snapshot' => json_encode($schools, JSON_THROW_ON_ERROR),
                'lease_expires_at' => $this->leaseExpiry(),
            ]) !== 1) {
                throw new DailyGenerationLeaseLost('Daily generation school snapshot lost its lease.');
            }
        });

        return $schools;
    }

    private function leaseQuery(GovProjectionGeneration $generation): Builder
    {
        return GovProjectionGeneration::query()->whereKey($generation->id)->where('kind', self::KIND)->where('status', 'building')
            ->where('lease_token', $generation->lease_token)->where('lease_expires_at', '>', DB::raw('clock_timestamp()'));
    }

    private function lockLease(GovProjectionGeneration $generation): void
    {
        if ($this->leaseQuery($generation)->lockForUpdate()->first() === null) {
            throw new DailyGenerationLeaseLost('Daily generation no longer owns a live building lease.');
        }
    }

    /** @param array<string, mixed>|null $checkpoint */
    private function renew(GovProjectionGeneration $generation, ?array $checkpoint = null): void
    {
        $values = ['lease_expires_at' => $this->leaseExpiry()];
        if ($checkpoint !== null) {
            $values['checkpoint'] = json_encode($checkpoint, JSON_THROW_ON_ERROR);
        }
        if ($this->leaseQuery($generation)->update($values) !== 1) {
            throw new DailyGenerationLeaseLost('Daily generation checkpoint lost its lease.');
        }
    }

    /** @return list<array{ministry_id: string, date: string, values: array<string, mixed>}> */
    private function rowsFor(string $schoolId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        for ($cursor = $from; $cursor <= $to; $cursor = $cursor->addDay()) {
            $day = $cursor->toDateString();
            foreach ($this->jurisdiction()->jurisdictionPairsForSchoolOn(schoolId: $schoolId, date: $day) as $pair) {
                $payload = $this->builder()->buildRow(ministryId: $pair['ministry_id'], schoolId: $schoolId, date: $cursor->toDateTimeImmutable());
                if ($payload === null || ($payload['date'] ?? null) !== $day
                    || ($payload['source_provenance']['completeness'] ?? null) !== 'complete') {
                    throw new CapabilityUnavailable('government.school.fact_inputs.daily_dashboard', 'school', 'Daily publication requires complete source facts for every intended school/day.');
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
        return RuntimeOwnerAdmission::resolveCollaborator($this->schools, LifecycleSchoolDirectory::class);
    }

    private function builder(): MinistryDashboardBuilder
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->builder, MinistryDashboardBuilder::class);
    }

    private function jurisdiction(): JurisdictionFilter
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->jurisdiction, JurisdictionFilter::class);
    }

    private function tenant(): TenantContext
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class);
    }
}
