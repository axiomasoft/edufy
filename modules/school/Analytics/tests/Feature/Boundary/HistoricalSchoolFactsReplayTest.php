<?php

declare(strict_types=1);

use Analytics\Application\Government\HistoricalSchoolFacts;
use Analytics\Contracts\SchoolFactsPublication;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Analytics\Domain\Models\SchoolFactPublication;
use Analytics\Infrastructure\Messaging\SchoolFactsPublisher;
use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-28T12:00:00Z'));
});

function historicalReplayOptions(string $school): array
{
    return ['--school' => $school, '--from' => '2024-10-09', '--to' => '2024-10-11', '--confirm' => true];
}

function historicalReplayTenant(string $school, Closure $work): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $school), $work);
}

function historicalReplayEvents(string $school): array
{
    return DB::table('carrier_outbox')->where('name', SchoolFactsPublisher::NAME)->where('origin_scope_id', $school)
        ->orderBy('created_at')->get()->map(fn (object $row): array => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR))->all();
}

it('replays real historical interval facts with suppression and keeps populated families partial', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    historicalReplayTenant($other, fn () => SchoolStaff::factory()->create(['school_id' => $other, 'hired_at' => '2020-01-01']));
    historicalReplayTenant($school, function () use ($school): void {
        $year = AcademicYear::factory()->create(['school_id' => $school, 'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31']);
        $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id, 'grade' => 5, 'is_active' => false]);
        foreach ([['2024-09-01', '2024-10-12', false], ['2024-10-11', null, true]] as [$enrolled, $left, $active]) {
            $enrollment = SchoolEnrollment::factory()->create(['school_id' => $school, 'enrolled_at' => $enrolled, 'left_at' => $left,
                'status' => $active ? 'active' : 'left', 'exit_basis' => $active ? null : 'transfer']);
            StudentEnrollment::factory()->create(['school_id' => $school, 'student_id' => $enrollment->student_id, 'class_id' => $class->id,
                'enrolled_at' => $enrolled, 'left_at' => $left, 'is_active' => $active]);
        }
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2024-09-01', 'fired_at' => '2024-10-12', 'is_active' => false]);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => null]);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2024-10-11']);
        SchoolAnalyticsDaily::factory()->create(['school_id' => $school, 'date' => '2024-10-10', 'attendance_rate' => '0.9000', 'avg_mark' => '4.10']);
    });
    $options = array_replace(historicalReplayOptions($school), ['--from' => '2024-10-10', '--to' => '2024-10-10']);
    $this->artisan('analytics:school-facts-replay', $options)->expectsOutput('2024-10-10 published partial')->assertSuccessful();
    $this->artisan('analytics:school-facts-replay', $options + ['--form' => 'contingent_counts', '--year-start' => '2024-09-01'])->assertSuccessful();
    $events = historicalReplayEvents($school);
    $daily = collect($events)->firstWhere('meta.form', 'daily_dashboard');
    $contingent = collect($events)->firstWhere('meta.form', 'contingent_counts');
    expect($events)->toHaveCount(2)
        ->and($daily['facts']['attendance_rate'])->toBeNull()->and($daily['facts']['avg_mark'])->toBeNull()
        ->and($daily['facts']['students_active_count'])->toBeNull()
        ->and(array_values($daily['facts']['students_active_by_class']))->toBe([null])
        ->and($daily['facts']['classes_count'])->toBe(1)->and($daily['facts']['staff_active_count'])->toBe(1)
        ->and($daily['meta']['suppression']['min_cell'])->toBe(5)
        ->and($daily['meta']['completeness'])->toBe('partial')
        ->and($contingent['facts']['students_total'])->toBe(1)
        ->and($contingent['facts']['students_by_grade'])->toBe(['5' => 1])
        ->and($contingent['facts']['admissions_count'])->toBe(1)->and($contingent['facts']['staff_total'])->toBe(1)
        ->and($contingent['meta']['completeness'])->toBe('partial')
        ->and(historicalReplayEvents($other))->toBe([]);
    historicalReplayTenant($school, function (): void {
        expect(SchoolFactPublication::query()->count())->toBe(2)
            ->and(SchoolFactPublication::query()->whereNotNull('published_at')->count())->toBe(2);
    });
});

it('bounds batches and resumes durable publications without creating absent daily projections', function (): void {
    $school = School::factory()->create()->id;
    $options = historicalReplayOptions($school) + ['--limit' => 1];
    $this->artisan('analytics:school-facts-replay', $options)->expectsOutput('2024-10-09 published missing')
        ->expectsOutput('Next batch: --after=2024-10-09')->assertSuccessful();
    $this->artisan('analytics:school-facts-replay', $options)->expectsOutput('2024-10-09 skipped missing')->assertSuccessful();
    $this->artisan('analytics:school-facts-replay', $options + ['--after' => '2024-10-09'])
        ->expectsOutput('2024-10-10 published missing')->expectsOutput('Next batch: --after=2024-10-10')->assertSuccessful();
    $this->artisan('analytics:school-facts-replay', $options + ['--after' => '2024-10-10'])->expectsOutput('2024-10-11 published missing')->assertSuccessful();
    $this->artisan('analytics:school-facts-replay', $options + ['--after' => '2024-10-11'])->assertSuccessful();
    expect(historicalReplayEvents($school))->toHaveCount(3);
    historicalReplayTenant($school, function (): void {
        expect(SchoolFactPublication::query()->count())->toBe(3)->and(SchoolAnalyticsDaily::query()->count())->toBe(0);
    });
});

it('commits each day separately and rolls back an appended event and checkpoint together on failure', function (): void {
    $school = School::factory()->create()->id;
    $publisher = app(SchoolFactsPublication::class);
    app()->instance(SchoolFactsPublication::class, new class($publisher) implements SchoolFactsPublication
    {
        public function __construct(private SchoolFactsPublication $publisher) {}

        public function publish(array $result): void
        {
            $this->publisher->publish($result);
            if ($result['meta']['period']['to'] === '2024-10-10') {
                throw new RuntimeException('replay publication failed');
            }
        }
    });
    $this->artisan('analytics:school-facts-replay', historicalReplayOptions($school))
        ->expectsOutput('2024-10-09 published missing')->expectsOutput('replay publication failed')->assertFailed();
    expect(historicalReplayEvents($school))->toHaveCount(1);
    historicalReplayTenant($school, fn () => expect(SchoolFactPublication::query()->count())->toBe(1));
    app()->instance(SchoolFactsPublication::class, $publisher);
    $this->artisan('analytics:school-facts-replay', historicalReplayOptions($school))
        ->expectsOutput('2024-10-09 skipped missing')->expectsOutput('2024-10-10 published missing')
        ->expectsOutput('2024-10-11 published missing')->assertSuccessful();
    expect(historicalReplayEvents($school))->toHaveCount(3);
    historicalReplayTenant($school, fn () => expect(SchoolFactPublication::query()->count())->toBe(3));
});

it('refreshes source corrections while retaining partial coverage and the canonical fact revision', function (): void {
    $school = School::factory()->create()->id;
    $options = historicalReplayOptions($school) + ['--form' => 'contingent_counts', '--year-start' => '2024-09-01', '--limit' => 1];
    $this->artisan('analytics:school-facts-replay', $options)->assertSuccessful();
    $first = historicalReplayEvents($school)[0];
    $this->travel(1)->minutes();
    $this->artisan('analytics:school-facts-replay', $options + ['--refresh' => true])->assertSuccessful();
    $second = historicalReplayEvents($school)[1];
    expect($second['meta']['revision'])->toBe($first['meta']['revision'])
        ->and($second['meta']['generation'])->toBeGreaterThan($first['meta']['generation']);
    historicalReplayTenant($school, fn () => SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2024-01-01']));
    $this->artisan('analytics:school-facts-replay', $options)->expectsOutput('2024-10-09 skipped partial')->assertSuccessful();
    expect(historicalReplayEvents($school))->toHaveCount(2);
    $this->travel(1)->minutes();
    $this->artisan('analytics:school-facts-replay', $options + ['--refresh' => true])->assertSuccessful();
    $third = historicalReplayEvents($school)[2];
    expect($third['facts']['staff_total'])->toBe(1)->and($third['meta']['revision'])->not->toBe($first['meta']['revision'])
        ->and($third['meta']['completeness'])->toBe('partial');
    historicalReplayTenant($school, function () use ($third): void {
        $row = SchoolFactPublication::query()->sole();
        expect($row->result_meta)->toBe($third['meta'])->and($row->published_at)->not->toBeNull();
    });
});

it('refreshes missing daily coverage when an owner projection arrives and separates suppression requests', function (): void {
    $school = School::factory()->create()->id;
    $options = historicalReplayOptions($school) + ['--limit' => 1];
    $this->artisan('analytics:school-facts-replay', $options)->assertSuccessful();
    historicalReplayTenant($school, fn () => SchoolAnalyticsDaily::factory()->create(['school_id' => $school, 'date' => '2024-10-09']));
    $this->artisan('analytics:school-facts-replay', $options)->expectsOutput('2024-10-09 skipped missing')->assertSuccessful();
    $this->artisan('analytics:school-facts-replay', $options + ['--refresh' => true])->expectsOutput('2024-10-09 published partial')->assertSuccessful();
    $this->artisan('analytics:school-facts-replay', $options + ['--min-cell' => 10])->expectsOutput('2024-10-09 published partial')->assertSuccessful();
    $events = historicalReplayEvents($school);
    expect($events)->toHaveCount(3)->and($events[0]['meta']['completeness'])->toBe('missing')
        ->and($events[2]['meta']['suppression']['min_cell'])->toBe(10);
    historicalReplayTenant($school, fn () => expect(SchoolFactPublication::query()->count())->toBe(2));
});

it('previews bounded contract requests without SQL or publication', function (): void {
    $school = (string) Str::uuid7();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $request = ['school_id' => $school, 'form' => 'contingent_counts', 'snapshot_date' => '2024-10-10', 'year_start' => '2024-09-01'];
    $options = historicalReplayOptions($school) + ['--form' => 'contingent_counts', '--year-start' => '2024-09-01',
        '--after' => '2024-10-09', '--limit' => 1, '--dry-run' => true];
    unset($options['--confirm']);
    $this->artisan('analytics:school-facts-replay', $options)->expectsOutput(json_encode($request, JSON_THROW_ON_ERROR))
        ->expectsOutput('Next batch: --after=2024-10-10')->assertSuccessful();
    expect($queries)->toBe([]);
});

it('rejects unsafe replay arguments before any SQL', function (array $change): void {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $options = array_replace(historicalReplayOptions((string) Str::uuid7()), $change);
    $this->artisan('analytics:school-facts-replay', $options)->assertFailed();
    expect($queries)->toBe([]);
})->with([
    'school required' => [['--school' => '']],
    'impossible date' => [['--from' => '2024-02-30']],
    'date suffix' => [['--from' => '2024-10-09T00:00:00Z']],
    'reversed dates' => [['--to' => '2024-10-08']],
    'today' => [['--to' => '2026-10-28']],
    'future' => [['--to' => '2026-10-29']],
    'empty batch' => [['--limit' => 0]],
    'oversized batch' => [['--limit' => 367]],
    'bad threshold' => [['--min-cell' => 0]],
    'unknown form' => [['--form' => 'unknown']],
    'missing annual start' => [['--form' => 'contingent_counts']],
    'late annual start' => [['--form' => 'contingent_counts', '--year-start' => '2024-10-10']],
    'early resume' => [['--after' => '2024-10-08']],
    'late resume' => [['--after' => '2024-10-12']],
    'confirmation required' => [['--confirm' => false]],
]);

it('denies replay outside the explicit school tenant before accessing facts or checkpoints', function (bool $platform): void {
    $school = School::factory()->create()->id;
    $key = $platform ? TenantKey::platform() : new TenantKey('school', (string) Str::uuid7());
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $request = ['school_id' => $school, 'form' => 'daily_dashboard', 'day' => '2024-10-10', 'min_cell' => 5];
    expect(fn () => app(TenantContext::class)->runFor($key, fn () => app(HistoricalSchoolFacts::class)->run($request)))
        ->toThrow(LogicException::class);
    expect($queries)->toBe([]);
})->with([false, true]);

it('rejects malformed direct replay requests and protects populated checkpoints from rollback', function (): void {
    $school = School::factory()->create()->id;
    historicalReplayTenant($school, function () use ($school): void {
        $replay = app(HistoricalSchoolFacts::class);
        $request = ['school_id' => $school, 'form' => 'daily_dashboard', 'day' => '2024-10-10', 'min_cell' => 5];
        foreach ([['day' => '2026-10-28'], ['min_cell' => 0], ['student_id' => (string) Str::uuid7()]] as $change) {
            expect(fn () => $replay->run(array_replace($request, $change)))->toThrow(InvalidArgumentException::class);
        }
        expect(SchoolFactPublication::query()->count())->toBe(0);
        $replay->run($request);
        $migration = require __DIR__.'/../../../database/migrations/2026_10_28_010000_create_jrn_school_fact_publications.php';
        expect(fn () => $migration->down())->toThrow(QueryException::class);
        expect(SchoolFactPublication::query()->count())->toBe(1);
    });
});

it('replays annual forms with real Journal counts and refreshes corrections without certifying history', function (): void {
    $school = School::factory()->create()->id;
    $year = historicalReplayTenant($school, function () use ($school): string {
        $year = AcademicYear::factory()->create(['school_id' => $school, 'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31']);
        $admission = GiaAdmission::factory()->admitted()->create(['school_id' => $school, 'academic_year_id' => $year->id, 'decided_on' => '2024-10-08']);
        $discipline = Discipline::factory()->create();
        GiaResult::factory()->create(['school_id' => $school, 'student_id' => $admission->student_id,
            'admission_id' => $admission->id, 'discipline_id' => $discipline->id, 'held_on' => '2024-10-09', 'passed' => true]);

        return $year->id;
    });
    $options = historicalReplayOptions($school) + ['--limit' => 1];
    $this->artisan('analytics:school-facts-replay', $options + ['--form' => 'academic_year'])
        ->expectsOutput('2024-10-09 published complete')->expectsOutput('Next batch: --after=2024-10-09')->assertSuccessful();
    $reportOptions = $options + ['--form' => 'report_counts', '--year-start' => '2024-09-01', '--academic-year-id' => $year];
    $this->artisan('analytics:school-facts-replay', $reportOptions)->expectsOutput('2024-10-09 published partial')->assertSuccessful();
    $first = historicalReplayEvents($school)[1];
    expect($first['facts']['gia_participants_count'])->toBe(1)->and($first['facts']['gia_passed_count'])->toBe(1)
        ->and($first['meta']['completeness'])->toBe('partial')->and($first['meta'])->not->toHaveKey('source_coverage');
    $this->artisan('analytics:school-facts-replay', $reportOptions)->expectsOutput('2024-10-09 skipped partial')->assertSuccessful();
    historicalReplayTenant($school, fn () => GiaResult::query()->update(['passed' => false]));
    $this->travel(1)->seconds();
    $this->artisan('analytics:school-facts-replay', $reportOptions + ['--refresh' => true])->assertSuccessful();
    $events = historicalReplayEvents($school);
    $updated = $events[2];
    expect($events)->toHaveCount(3)->and($updated['facts']['gia_passed_count'])->toBe(0)
        ->and($updated['meta']['revision'])->not->toBe($first['meta']['revision'])
        ->and($updated['meta']['generation'])->toBeGreaterThan($first['meta']['generation'])
        ->and($updated['meta']['completeness'])->toBe('partial');
});

it('rejects annual replay with a wrong year binding without publishing or retaining a checkpoint', function (): void {
    $school = School::factory()->create()->id;
    $year = historicalReplayTenant($school, fn () => AcademicYear::factory()->create([
        'school_id' => $school, 'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31',
    ])->id);
    $options = historicalReplayOptions($school) + ['--form' => 'report_counts', '--year-start' => '2024-09-01', '--academic-year-id' => $year, '--limit' => 1];
    foreach ([['--academic-year-id' => (string) Str::uuid7()], ['--year-start' => '2024-08-01']] as $change) {
        $this->artisan('analytics:school-facts-replay', array_replace($options, $change))
            ->expectsOutput('Report facts do not belong to the requested academic year.')->assertFailed();
    }
    expect(historicalReplayEvents($school))->toBe([]);
    historicalReplayTenant($school, fn () => expect(SchoolFactPublication::query()->count())->toBe(0));
});

it('previews annual replay forms and rejects missing report arguments without SQL', function (): void {
    $school = (string) Str::uuid7();
    $year = (string) Str::uuid7();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $options = historicalReplayOptions($school) + ['--limit' => 1, '--dry-run' => true];
    $this->artisan('analytics:school-facts-replay', $options + ['--form' => 'academic_year'])
        ->expectsOutput(json_encode(['school_id' => $school, 'form' => 'academic_year', 'date' => '2024-10-09']))->assertSuccessful();
    $this->artisan('analytics:school-facts-replay', $options + ['--form' => 'report_counts', '--year-start' => '2024-09-01', '--academic-year-id' => $year])
        ->expectsOutput(json_encode(['school_id' => $school, 'form' => 'report_counts', 'snapshot_date' => '2024-10-09', 'year_start' => '2024-09-01', 'academic_year_id' => $year]))->assertSuccessful();
    foreach ([[], ['--year-start' => '2024-09-01'], ['--year-start' => '2024-09-01', '--academic-year-id' => 'bad']] as $extra) {
        $this->artisan('analytics:school-facts-replay', $options + ['--form' => 'report_counts'] + $extra)->assertFailed();
    }
    expect($queries)->toBe([]);
});
