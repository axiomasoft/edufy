<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ministry\MinistrySchoolDashboardReader;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\Ministry;
use Government\Domain\Showcase\GovSourceRegistry;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Illuminate\Support\Str;

/**
 * C2.2 items 2 and 4: the daily rebuild is a durable generation. A run killed mid-way leaves an invisible building
 * generation; the next run resumes it from the checkpoint (finished schools are not fetched again) and the rows become
 * visible only when the generation completes. A newer rebuild never shows half its rows.
 */
final class DailyGenerationTest extends ServiceTestCase
{
    /** @var array<string, int> */
    public array $fetches = [];

    public ?string $failFor = null;

    public int $staff = 4;

    public bool $allow = true;

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_killed_run_resumes_from_checkpoint_and_switches_only_when_complete(): void
    {
        [$a, $b, $ministry] = $this->world();
        $runAt = new DateTimeImmutable('2026-10-12 03:00:00 UTC');
        $window = IncrementalWindow::backfill(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10'));

        $this->failFor = $b;
        try {
            $this->job()->run($runAt, $window);
            $this->fail('expected the run to stop at the second school');
        } catch (CapabilityUnavailable) {
        }
        $generation = $this->platform(fn () => GovProjectionGeneration::query()->sole());
        $this->assertSame(['building', ['last_school' => $a], 1], [$generation->status, $generation->checkpoint, $generation->attempts]);
        $this->assertNotNull($generation->last_error);
        $this->assertSame([], $this->visible($ministry));

        $this->failFor = null;
        $this->assertSame(1, $this->job()->run($runAt, $window));
        $generation->refresh();
        $this->assertSame(['complete', 2], [$generation->status, $generation->attempts]);
        $this->assertSame(1, $this->fetches[$a], 'a finished school is not fetched again after resume');
        $this->assertSame([$a => 4, $b => 4], $this->visible($ministry));

        $this->staff = 9;
        $this->failFor = $b;
        try {
            $this->job()->run($runAt, $window);
        } catch (CapabilityUnavailable) {
        }
        $this->assertSame([$a => 4, $b => 4], $this->visible($ministry), 'a half-built rebuild stays invisible');
        $this->failFor = null;
        $this->job()->run($runAt, $window);
        $this->assertSame([$a => 9, $b => 9], $this->visible($ministry));
    }

    /** C2.2: government.dashboard.read — the ministry reader sees only complete generations and asks authorization now. */
    public function test_dashboard_reader_shows_complete_generations_to_an_authorized_official_only(): void
    {
        [$a, $b, $ministry] = $this->world();
        $official = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $window = IncrementalWindow::backfill(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10'));
        $this->job()->run(new DateTimeImmutable('2026-10-12 03:00:00 UTC'), $window);
        $reader = fn () => app(MinistrySchoolDashboardReader::class)->read($official, $ministry, $b);
        $this->assertSame(8, $reader()['students_active_count'] ?? null);
        app(TenantContext::class)->runFor(new TenantKey('school', $b), function () use ($b): void {
            $row = GovMinistrySchoolStatsDaily::query()->where('gov_ministry_school_stats_daily.school_id', $b)->sole();
            $this->assertSame('partial', $row->source_provenance['completeness']);
            $this->assertSame('source-r1', $row->source_provenance['revision']);
        });

        $this->staff = 9;
        $this->failFor = $b;
        try {
            $this->job()->run(new DateTimeImmutable('2026-10-12 03:00:00 UTC'), $window);
        } catch (CapabilityUnavailable) {
        }
        $this->assertSame(8, $reader()['students_active_count'] ?? null, 'a building generation is invisible to the reader');

        $this->allow = false;
        $this->assertNull($reader());
    }

    /** Replaces legacy MinistryDashboardTest: rows only for the subordination period; a rerun changes nothing visible. */
    public function test_rows_follow_jurisdiction_periods_and_a_rerun_is_idempotent(): void
    {
        [$a, $b, $ministry] = $this->world();
        $other = Ministry::factory()->create()->id;
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        app(TenantContext::class)->runFor(new TenantKey('school', $b), fn () => app(ChangeSchoolJurisdiction::class)
            ->execute(schoolId: $b, newMinistryId: $other, actorId: $actor, effectiveFrom: '2026-06-01'));
        $builder = app(MinistryDashboardBuilder::class);
        $this->assertNull($builder->buildRow(ministryId: $ministry, schoolId: (string) Str::uuid7(), date: new DateTimeImmutable('2026-03-01')), 'no history, no row');
        $this->assertNotNull($builder->buildRow(ministryId: $ministry, schoolId: $b, date: new DateTimeImmutable('2026-03-15')));
        $this->assertNull($builder->buildRow(ministryId: $ministry, schoolId: $b, date: new DateTimeImmutable('2026-07-01')));
        $this->assertNotNull($builder->buildRow(ministryId: $other, schoolId: $b, date: new DateTimeImmutable('2026-07-01')));

        $window = IncrementalWindow::backfill(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10'));
        $this->job()->run(new DateTimeImmutable('2026-10-12 03:00:00 UTC'), $window);
        $first = [$this->visible($ministry), $this->visible($other)];
        $this->job()->run(new DateTimeImmutable('2026-10-12 03:00:00 UTC'), $window);
        $this->assertSame([[$a => 4], [$b => 4]], $first);
        $this->assertSame($first, [$this->visible($ministry), $this->visible($other)]);

        $this->expectException(\InvalidArgumentException::class);
        app(GovSourceRegistry::class)->assertRegisterable('AiCore\\Domain\\Models\\KnowledgeMapEntry');
    }

    /** @return array<string, int> staff count per school among visible rows (newest complete generation per school/date) */
    private function visible(string $ministry): array
    {
        $out = [];
        foreach ([$this->schools[0], $this->schools[1]] as $school) {
            $row = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => GovMinistrySchoolStatsDaily::latestVisible($ministry, $school));
            if ($row !== null) {
                $out[$school] = $row->staff_active_count;
            }
        }

        return $out;
    }

    /** @var list<string> */
    private array $schools = [];

    /** @return array{string, string, string} */
    private function world(): array
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->schools = [(string) Str::uuid7(), (string) Str::uuid7()];
        sort($this->schools);
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $ministry = Ministry::factory()->create()->id;
        foreach ($this->schools as $school) {
            app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ChangeSchoolJurisdiction::class)
                ->execute(schoolId: $school, newMinistryId: $ministry, actorId: $actor, effectiveFrom: '2026-01-01'));
        }
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturnCallback(fn (string $key): mixed => $key === 'gov.aggregate_suppression_k' ? 5 : null);
        $this->app->instance(SettingsPort::class, $settings);
        $this->app->instance(MinistryAuthorization::class, new class($this) implements MinistryAuthorization
        {
            public function __construct(private DailyGenerationTest $test) {}

            public function grants(string $userId, string $panelId, string $permission): bool
            {
                return $this->test->allow;
            }

            public function isPlatformAdmin(string $userId): bool
            {
                return false;
            }

            public function withinContext(string $userId, string $panelId, string $type, string $id, callable $operation): mixed
            {
                return $operation();
            }
        });
        $directory = $this->createMock(LifecycleSchoolDirectory::class);
        $directory->method('schoolIds')->willReturn(array_reverse($this->schools));
        $this->app->instance(LifecycleSchoolDirectory::class, $directory);
        $test = $this;
        $this->app->instance(GovernmentSchoolFacts::class, new class($test) implements GovernmentSchoolFacts
        {
            public function __construct(private DailyGenerationTest $test) {}

            public function dailyFacts(string $schoolId, string $day): array
            {
                if ($schoolId === $this->test->failFor) {
                    throw new CapabilityUnavailable('government.school.government_school_facts.daily_facts', 'school', 'wire:unavailable:not_applied');
                }
                $this->test->fetches[$schoolId] = ($this->test->fetches[$schoolId] ?? 0) + 1;

                return ['attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => $this->test->staff * 2, 'students_active_by_class' => [],
                    'classes_count' => 1, 'staff_active_count' => $this->test->staff,
                    'source_provenance' => ['completeness' => 'partial', 'revision' => 'source-r1', 'as_of' => $day, 'generation' => 1]];
            }

            public function academicYearOn(string $schoolId, string $date): ?array
            {
                return null;
            }

            public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
            {
                return [];
            }

            public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
            {
                return [];
            }

            public function contingentCountsWithMeta(string $schoolId, string $snapshotDate, string $yearStart): array
            {
                throw new \LogicException('not used');
            }

            public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
            {
                throw new \LogicException('not used');
            }
        });

        return [$this->schools[0], $this->schools[1], $ministry];
    }

    private function job(): RebuildMinistryStatsDailyJob
    {
        $this->app->forgetScopedInstances();

        return app(RebuildMinistryStatsDailyJob::class);
    }

    private function platform(\Closure $run): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $run);
    }
}
