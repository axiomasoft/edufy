<?php

declare(strict_types=1);

use Analytics\Application\Daily\IncrementalWindow;
use Analytics\Application\Daily\SchoolAnalyticsJob;
use Analytics\Application\Ports\Ai\AtRiskStudentsReader;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Analytics\Tests\Support\ScriptedOwnerSources;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\SchoolPolicy;

uses(RefreshDatabase::class)->group('Analytics');

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-18 02:00:00', 'UTC'));
    SchoolPolicy::forEverySchool(['analytics.school_daily_max_window_minutes' => 120, 'gov.aggregate_suppression_k' => 5]);
    ScriptedOwnerSources::bind();
});

it('produces identical rows when the nightly job runs twice for the same date', function (): void {
    $school = School::factory()->create();
    $runAt = new DateTimeImmutable('2026-09-18 02:00:00 UTC');
    $job = app(SchoolAnalyticsJob::class);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($job, $runAt, $school): void {
        $job->run(runAt: $runAt);
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($job, $runAt): void {
            $first = SchoolAnalyticsDaily::query()->sole()->getAttributes();
            app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => $job->run(runAt: $runAt));
            expect(SchoolAnalyticsDaily::query()->sole()->getAttributes())->toBe($first);
        });
    });
});

it('does not rewrite day-before-yesterday when nightly job runs for today', function (): void {
    $school = School::factory()->create();
    $dayBeforeYesterday = CarbonImmutable::parse('2026-09-15', 'UTC');
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $dayBeforeYesterday): void {
        SchoolAnalyticsDaily::factory()->create([
            'school_id' => $school->id,
            'date' => $dayBeforeYesterday->format('Y-m-d'),
            'attendance_rate' => '0.7500',
            'avg_mark' => '4.20',
        ]);
    });

    $beforeHash = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): string => md5(json_encode(SchoolAnalyticsDaily::query()->sole()->getAttributes(), JSON_THROW_ON_ERROR)));
    app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => app(SchoolAnalyticsJob::class)->run(runAt: new DateTimeImmutable('2026-09-18 02:00:00 UTC')));
    $afterHash = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): string => md5(json_encode(
        SchoolAnalyticsDaily::query()->whereDate('date', '2026-09-15')->sole()->getAttributes(),
        JSON_THROW_ON_ERROR,
    )));

    expect($afterHash)->toBe($beforeHash)
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): bool => SchoolAnalyticsDaily::query()->whereDate('date', '2026-09-17')->exists()))->toBeTrue();
});

it('backfill rewrites only the requested dates and logs them', function (): void {
    Log::spy();
    $school = School::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        SchoolAnalyticsDaily::factory()->create(['school_id' => $school->id, 'date' => '2026-09-10', 'attendance_rate' => '0.1000']);
        SchoolAnalyticsDaily::factory()->create(['school_id' => $school->id, 'date' => '2026-09-11', 'attendance_rate' => '0.2000']);
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        Artisan::call('analytics:school-daily-backfill', [
            '--from' => '2026-09-10',
            '--to' => '2026-09-10',
            '--confirm' => true,
        ]);
    });

    Log::shouldHaveReceived('info')->with('analytics.school_daily.backfill.rewrite', ['date' => '2026-09-10']);
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function (): void {
        expect(SchoolAnalyticsDaily::query()->whereDate('date', '2026-09-11')->value('attendance_rate'))->toBe('0.2000');
    });
});

it('records performance timing for a multi-school fixture', function (): void {
    Log::spy();
    foreach (range(1, 5) as $_) {
        School::factory()->create();
    }

    $started = microtime(as_float: true);
    app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => app(SchoolAnalyticsJob::class)->run(runAt: new DateTimeImmutable('2026-09-18 02:00:00 UTC')));
    $elapsedMs = (int) round((microtime(as_float: true) - $started) * 1000);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'analytics.school_daily.completed'
        && isset($context['duration_ms'], $context['row_count'])
        && $context['row_count'] >= 5);
    expect($elapsedMs)->toBeGreaterThanOrEqual(0);
});

it('registers nightly D-1 school analytics on the application schedule', function (): void {
    $events = app(Schedule::class)->events();
    $matched = array_filter(
        $events,
        static fn ($event): bool => str_contains((string) ($event->command ?? ''), 'analytics:school-daily'),
    );

    expect($matched)->not->toBeEmpty();
    $event = array_values($matched)[0];
    expect($event->timezone)->toBe('UTC')
        ->and($event->expression)->toBe('0 2 * * *');
});

it('runs analytics:school-daily for D-1 without duplicating rows on second invocation', function (): void {
    $school = School::factory()->create();
    $expectedDate = CarbonImmutable::now('UTC')->subDay()->format('Y-m-d');

    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        Artisan::call('analytics:school-daily');
        Artisan::call('analytics:school-daily');
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($expectedDate): void {
        expect(SchoolAnalyticsDaily::query()->whereDate('date', $expectedDate)->count())->toBe(1);
    });
});

it('rejects backfill ranges that include today or future dates', function (): void {
    $window = IncrementalWindow::backfill(
        from: new DateTimeImmutable('2026-09-17'),
        to: new DateTimeImmutable('2026-09-18'),
    );

    expect(fn () => $window->dates(runAt: new DateTimeImmutable('2026-09-18 02:00:00 UTC')))
        ->toThrow(InvalidArgumentException::class);
});

it('fails closed for the day while the ai owner serves no at-risk count', function (): void {
    $school = School::factory()->create();
    app()->forgetInstance(AtRiskStudentsReader::class);
    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => app(SchoolAnalyticsJob::class)->run(runAt: new DateTimeImmutable('2026-09-18 02:00:00 UTC'))))
        ->toThrow(CapabilityUnavailable::class, 'school.ai.at_risk_students_reader.countBelowThreshold');
    expect(app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): int => SchoolAnalyticsDaily::query()->count()))->toBe(0);
});
