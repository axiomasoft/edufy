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
use Government\Domain\Models\GovProjectionPublication;
use Government\Domain\Models\Ministry;
use Government\Domain\Showcase\GovSourceRegistry;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Jobs\DailyGenerationLeaseLost;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * The daily rebuild is a durable generation. A run killed mid-way leaves an invisible building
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

    public ?string $completeness = 'complete';

    public string $sourceRevision = 'source-r1';

    public int $sourceGeneration = 1;

    /** @var list<Process> */
    private array $workers = [];

    private ?string $barrier = null;

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0, 9);
            }
        }
        if ($this->barrier !== null) {
            foreach (glob($this->barrier.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->barrier);
        }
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

    /** government.dashboard.read — the ministry reader sees only complete generations and asks authorization now. */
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
            $this->assertSame('complete', $row->source_provenance['completeness']);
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

    public function test_two_runtime_workers_contend_for_creation_and_only_one_runs_under_an_active_lease(): void
    {
        $this->world();
        // Both workers reach claim while there is no building row. Release them against the real database together.
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:daily_stats:claim']);
        try {
            $first = $this->worker('first', ['pause' => 'directory']);
            $second = $this->worker('second', ['pause' => 'directory']);
            foreach (['first' => $first, 'second' => $second] as $slot => $worker) {
                $this->await(function () use ($slot): bool {
                    DB::select('SELECT pg_stat_clear_snapshot()');

                    return (bool) DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock') AS waiting", ['edufy-daily-'.$slot])->waiting;
                }, $worker);
            }
        } finally {
            DB::commit();
        }
        $this->await(fn (): bool => is_file($this->barrier.'/first.paused') || is_file($this->barrier.'/second.paused'), $first, $second);
        $winner = is_file($this->barrier.'/first.paused') ? 'first' : 'second';
        $loser = $winner === 'first' ? $second : $first;
        $this->assertSame(['login' => 'government_runtime', 'count' => 0], $this->workerResult($loser));
        $generation = $this->generation();
        $this->assertSame(['building', 1, null], [$generation->status, $generation->attempts, $generation->checkpoint]);
        $this->assertNotNull($generation->lease_token);
        $this->assertGenerationUnlocked();
        touch($this->barrier.'/'.$winner.'.release');
        $this->assertSame(['login' => 'government_runtime', 'count' => 2], $this->workerResult($winner === 'first' ? $first : $second));
        $this->assertSame(1, $this->platform(fn () => GovProjectionGeneration::query()->count()));
        $this->assertSame('complete', $this->generation()->status);
    }

    public function test_sigkill_preserves_checkpoint_and_takeover_resumes_after_lease_expiry(): void
    {
        [$a, $b, $ministry] = $this->world();
        $old = $this->worker('killed', ['pause' => 'facts:'.$b.':2026-10-10']);
        $this->paused('killed', $old);
        $generation = $this->generation();
        $this->assertSame(['last_school' => $a], $generation->checkpoint);
        $this->assertSame([], $this->visible($ministry));
        $this->assertGenerationUnlocked();
        $old->signal(9);
        $old->wait();
        $this->assertTrue($old->hasBeenSignaled());
        $this->assertSame(9, $old->getTermSignal());
        $busy = $this->worker('still-leased');
        $this->assertSame(0, $this->workerResult($busy)['count']);
        $this->assertSame($generation->lease_token, $this->generation()->lease_token);
        $this->expireLease();
        $next = $this->worker('resumed');
        $this->assertSame(1, $this->workerResult($next)['count']);
        $resumed = $this->generation();
        $this->assertSame([$generation->id, 'complete', 2, ['last_school' => $b]], [$resumed->id, $resumed->status, $resumed->attempts, $resumed->checkpoint]);
        $this->assertNotSame($generation->lease_token, $resumed->lease_token);
        $this->assertSame([$a => 4, $b => 4], $this->visible($ministry));
        $events = (string) file_get_contents($this->barrier.'/resumed.events');
        $this->assertStringNotContainsString('facts:'.$a, $events);
        $this->assertStringContainsString('facts:'.$b, $events);
    }

    public function test_stale_chunk_cannot_change_rows_checkpoint_or_error_during_successor_lease(): void
    {
        [$a, $b, $ministry] = $this->world();
        $old = $this->worker('stale', ['pause' => 'facts:'.$b.':2026-10-10']);
        $this->paused('stale', $old);
        $this->expireLease();
        $next = $this->worker('takeover', ['pause' => 'facts:'.$b.':2026-10-10', 'staff' => 9]);
        $this->paused('takeover', $next);
        $before = $this->generation()->getAttributes();
        touch($this->barrier.'/stale.release');
        $this->assertSame(['login' => 'government_runtime', 'lost' => true], $this->workerResult($old));
        $this->assertSame($before, $this->generation()->getAttributes());
        $this->assertSame(['last_school' => $a], $this->generation()->checkpoint);
        $this->assertSame(0, $this->schoolRows($b));
        touch($this->barrier.'/takeover.release');
        $this->assertSame(1, $this->workerResult($next)['count']);
        $this->assertSame([$a => 4, $b => 9], $this->visible($ministry));
    }

    public function test_stale_error_cannot_change_a_completed_generation(): void
    {
        [, $b, $ministry] = $this->world();
        $old = $this->worker('old-error', ['pause' => 'facts:'.$b.':2026-10-10', 'fail' => true]);
        $this->paused('old-error', $old);
        $this->expireLease();
        $this->assertSame(1, $this->workerResult($this->worker('completed', ['staff' => 9]))['count']);
        $before = $this->generation()->getAttributes();
        $visible = $this->visible($ministry);
        touch($this->barrier.'/old-error.release');
        $this->assertSame(['login' => 'government_runtime', 'old_error' => true], $this->workerResult($old));
        $this->assertSame($before, $this->generation()->getAttributes());
        $this->assertSame($visible, $this->visible($ministry));
    }

    public function test_stale_chunk_cannot_change_a_completed_generation(): void
    {
        [, $b, $ministry] = $this->world();
        $old = $this->worker('old-chunk', ['pause' => 'facts:'.$b.':2026-10-10']);
        $this->paused('old-chunk', $old);
        $this->expireLease();
        $this->assertSame(1, $this->workerResult($this->worker('finished-chunk', ['staff' => 9]))['count']);
        $before = $this->generation()->getAttributes();
        $visible = $this->visible($ministry);
        touch($this->barrier.'/old-chunk.release');
        $this->assertTrue($this->workerResult($old)['lost']);
        $this->assertSame($before, $this->generation()->getAttributes());
        $this->assertSame($visible, $this->visible($ministry));
    }

    public function test_stale_finalize_is_rejected_while_successor_is_building(): void
    {
        $this->world();
        $old = $this->worker('old-finalize', ['schools' => [], 'pause' => 'finalize']);
        $this->paused('old-finalize', $old);
        $this->expireLease();
        $next = $this->worker('new-finalize', ['schools' => [], 'pause' => 'finalize']);
        $this->paused('new-finalize', $next);
        $before = $this->generation()->getAttributes();
        touch($this->barrier.'/old-finalize.release');
        $this->assertTrue($this->workerResult($old)['lost']);
        $this->assertSame($before, $this->generation()->getAttributes());
        touch($this->barrier.'/new-finalize.release');
        $this->assertSame(0, $this->workerResult($next)['count']);
        $this->assertSame('complete', $this->generation()->status);
        $this->assertSame([], $this->generation()->school_ids_snapshot, 'an explicit empty snapshot differs from unprepared null');
        $this->assertStringNotContainsString('directory', (string) file_get_contents($this->barrier.'/new-finalize.events'));
    }

    public function test_expired_worker_cannot_renew_or_write_even_before_takeover(): void
    {
        [, $b] = $this->world();
        $old = $this->worker('expired', ['pause' => 'facts:'.$b.':2026-10-10']);
        $this->paused('expired', $old);
        $this->expireLease();
        $before = $this->generation()->getAttributes();
        touch($this->barrier.'/expired.release');
        $this->assertTrue($this->workerResult($old)['lost']);
        $this->assertSame($before, $this->generation()->getAttributes());
        $this->assertSame(0, $this->schoolRows($b));
    }

    public function test_stale_finalize_cannot_repoint_after_successor_publication(): void
    {
        $this->world();
        $old = $this->worker('stale-publish', ['schools' => [], 'pause' => 'finalize']);
        $this->paused('stale-publish', $old);
        $this->expireLease();
        $this->assertSame(0, $this->workerResult($this->worker('successor-publish', ['schools' => []]))['count']);
        $head = $this->acceptedHead();
        $before = $this->generation()->getAttributes();
        touch($this->barrier.'/stale-publish.release');
        $this->assertTrue($this->workerResult($old)['lost']);
        $this->assertSame($head, $this->acceptedHead());
        $this->assertSame($before, $this->generation()->getAttributes());
    }

    public function test_school_replacement_queues_behind_an_active_generation_without_remote_io(): void
    {
        [$a, $b, $ministry] = $this->world();
        $active = $this->worker('active-daily', ['pause' => 'facts:'.$b.':2026-10-10']);
        $this->paused('active-daily', $active);
        $this->assertSame(0, $this->job()->recalculateSchool($a, new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10')));
        $this->assertSame([], $this->fetches);
        $this->assertSame($a, $this->platform(fn () => GovProjectionGeneration::query()->where('status', 'pending')->sole()->scope_school_id));
        touch($this->barrier.'/active-daily.release');
        $this->workerResult($active);
        $this->staff = 9;
        $this->assertSame(1, $this->job()->workNext());
        $this->assertSame([$a => 9, $b => 4], $this->visible($ministry));
    }

    public function test_owner_catalog_contains_registered_publication_table_functions_and_triggers(): void
    {
        $this->world();
        $functions = DB::select("SELECT p.proname AS name, p.prosecdef AS security_definer FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'government' AND p.proname LIKE 'gov_daily_%' ORDER BY p.proname");
        $this->assertSame(['gov_daily_advance_publication', 'gov_daily_preserve_generation', 'gov_daily_preserve_rows'], array_column($functions, 'name'));
        $this->assertSame([false, false, false], array_column($functions, 'security_definer'));
        $triggers = DB::select("SELECT c.relname AS table_name, t.tgname AS name FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'government' AND t.tgname LIKE 'gov_daily_%' ORDER BY t.tgname");
        $this->assertSame(['gov_daily_generation_immutable', 'gov_daily_publication_advance', 'gov_daily_rows_immutable'], array_column($triggers, 'name'));
        $catalog = json_decode((string) file_get_contents(base_path('bootstrap/catalog/data-ownership.json')), true, flags: JSON_THROW_ON_ERROR);
        $ids = array_column($catalog['objects'], 'id');
        $this->assertContains('table:gov_projection_publications', $ids);
        foreach ($functions as $function) {
            $this->assertContains('function:'.$function->name, $ids);
        }
        foreach ($triggers as $trigger) {
            $this->assertContains('trigger:'.$trigger->table_name.'.'.$trigger->name, $ids);
        }
        fwrite(STDOUT, 'Daily projection owner catalog '.json_encode(['functions' => $functions, 'triggers' => $triggers], JSON_THROW_ON_ERROR)."\n");
    }

    public function test_expiry_during_chunk_rolls_back_rows_and_checkpoint_together(): void
    {
        [$a] = $this->world();
        $connection = DB::connection();
        $events = $connection->getEventDispatcher();
        $connection->setEventDispatcher(clone $events);
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'insert into "gov_ministry_school_stats_daily"')) {
                $this->expireLease();
            }
        });
        try {
            $this->job()->run(new DateTimeImmutable('2026-10-12'));
            $this->fail('Expired chunk must roll back.');
        } catch (DailyGenerationLeaseLost) {
        } finally {
            $connection->setEventDispatcher($events);
        }
        $this->assertSame(0, $this->schoolRows($a));
        $this->assertNull($this->generation()->checkpoint);
        $this->assertSame('building', $this->generation()->status);
    }

    public function test_backfill_commits_one_day_and_recovers_within_a_school(): void
    {
        [$a, $b] = $this->world();
        $old = $this->worker('backfill-killed', ['from' => '2026-10-09', 'pause' => 'facts:'.$a.':2026-10-10']);
        $this->paused('backfill-killed', $old);
        $this->assertEquals(['last_school' => null, 'school' => $a, 'last_date' => '2026-10-09'], $this->generation()->checkpoint);
        $this->assertSame(1, $this->schoolRows($a));
        $old->signal(9);
        $old->wait();
        $this->expireLease();
        $this->assertSame(3, $this->workerResult($this->worker('backfill-resumed'))['count']);
        $this->assertSame(2, $this->schoolRows($a));
        $this->assertSame(2, $this->schoolRows($b));
        $this->assertStringNotContainsString('facts:'.$a.':2026-10-09', (string) file_get_contents($this->barrier.'/backfill-resumed.events'));
    }

    public function test_rebuild_refuses_an_ambient_transaction_before_remote_io(): void
    {
        $this->world();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('outside a SQL transaction');
        DB::transaction(fn () => $this->job()->run(new DateTimeImmutable('2026-10-12')));
    }

    public function test_explicit_lineage_preserves_history_and_removes_disappeared_schools_in_overlapping_windows(): void
    {
        [$a, $b, $ministry] = $this->world();
        $runAt = new DateTimeImmutable('2026-10-12');
        $this->job()->run($runAt, IncrementalWindow::backfill(new DateTimeImmutable('2026-10-08'), new DateTimeImmutable('2026-10-10')));
        $parent = $this->acceptedHead();
        $directory = $this->createMock(LifecycleSchoolDirectory::class);
        $directory->method('schoolIds')->willReturn([$a]);
        $this->app->instance(LifecycleSchoolDirectory::class, $directory);
        $this->staff = 9;
        $window = IncrementalWindow::backfill(new DateTimeImmutable('2026-10-09'), new DateTimeImmutable('2026-10-10'));
        $this->assertSame(2, $this->job()->run($runAt, $window));
        $child = $this->acceptedHead();
        $this->assertSame($parent, $this->platform(fn () => GovProjectionGeneration::query()->findOrFail($child)->base_generation_id));
        $this->assertSame(['2026-10-10' => 9, '2026-10-09' => 9, '2026-10-08' => 4], $this->history($ministry, $a));
        $this->assertSame(['2026-10-08' => 4], $this->history($ministry, $b), 'absence in a rebuilt all-school window deletes, outside history survives');
        $this->job()->run($runAt, $window);
        $this->assertSame(['2026-10-08' => 4], $this->history($ministry, $b));
        $this->job()->run($runAt, IncrementalWindow::backfill(new DateTimeImmutable('2026-10-08'), new DateTimeImmutable('2026-10-08')));
        $this->assertSame([], $this->history($ministry, $b), 'a later window can remove the last inherited row');
    }

    public function test_school_replacement_removes_disappeared_jurisdiction_and_preserves_other_scopes(): void
    {
        [$a, $b, $ministry] = $this->world();
        $this->job()->run(new DateTimeImmutable('2026-10-12'), IncrementalWindow::backfill(new DateTimeImmutable('2026-10-09'), new DateTimeImmutable('2026-10-10')));
        $other = Ministry::factory()->create()->id;
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        app(TenantContext::class)->runFor(new TenantKey('school', $a), fn () => app(ChangeSchoolJurisdiction::class)
            ->execute(schoolId: $a, newMinistryId: $other, actorId: $actor, effectiveFrom: '2026-10-10'));
        $this->assertSame(1, $this->job()->recalculateSchool($a, new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10')));
        $this->assertSame(['2026-10-09' => 4], $this->history($ministry, $a));
        $this->assertSame(['2026-10-10' => 4], $this->history($other, $a));
        $this->assertSame(['2026-10-10' => 4, '2026-10-09' => 4], $this->history($ministry, $b));
        $this->assertSame('replace_school_window', $this->platform(fn () => GovProjectionGeneration::query()->findOrFail($this->acceptedHead())->publication_mode));
    }

    public function test_partial_missing_and_unknown_sources_cannot_publish_or_advance_the_failed_chunk(): void
    {
        [$a, , $ministry] = $this->world();
        $runAt = new DateTimeImmutable('2026-10-12');
        $this->job()->run($runAt);
        $accepted = $this->acceptedHead();
        foreach (['partial', 'missing', null] as $completeness) {
            $this->completeness = $completeness;
            try {
                $this->job()->run($runAt);
                $this->fail('Incomplete source must deny publication.');
            } catch (CapabilityUnavailable) {
            }
            $this->assertSame($accepted, $this->acceptedHead());
            $pending = $this->platform(fn () => GovProjectionGeneration::query()->where('status', 'building')->sole());
            $this->assertNull($pending->checkpoint);
            $this->assertNull($pending->published_at);
            $this->assertSame(['2026-10-11' => 4], $this->history($ministry, $a));
        }
        $this->completeness = 'complete';
        $this->staff = 9;
        $this->job()->run($runAt);
        $this->assertSame(['2026-10-11' => 9], $this->history($ministry, $a));
    }

    public function test_recompute_keeps_each_source_revision_and_generation_through_the_dashboard(): void
    {
        [$school, , $ministry] = $this->world();
        $official = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $window = IncrementalWindow::backfill(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10'));
        $runAt = new DateTimeImmutable('2026-10-12');
        $reader = fn () => app(MinistrySchoolDashboardReader::class)->read($official, $ministry, $school);
        $this->job()->run($runAt, $window);
        $first = $this->acceptedHead();
        $this->assertSame('source-r1', $reader()['source_provenance']['revision']);

        $this->sourceRevision = 'source-r2';
        $this->sourceGeneration = 2;
        $this->staff = 9;
        $this->job()->run($runAt, $window);
        $this->assertNotSame($first, $this->acceptedHead());
        $current = $reader();
        $this->assertSame(['complete', 'source-r2', 2, 18], [$current['completeness'], $current['source_provenance']['revision'],
            $current['source_provenance']['generation'], $current['students_active_count']]);
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $first): void {
            $previous = GovMinistrySchoolStatsDaily::query()->where('gov_ministry_school_stats_daily.school_id', $school)
                ->where('generation_id', $first)->sole();
            $this->assertSame(['source-r1', 1], [$previous->source_provenance['revision'], $previous->source_provenance['generation']]);
        });
    }

    public function test_legacy_complete_and_unversioned_rows_are_never_inferred_as_verified_history(): void
    {
        [$a, , $ministry] = $this->world();
        $legacy = $this->platform(fn () => GovProjectionGeneration::query()->create(['kind' => 'daily_stats', 'status' => 'complete',
            'window_from' => '2026-10-10', 'window_to' => '2026-10-10', 'high_water_mark' => now('UTC')]));
        app(TenantContext::class)->runFor(new TenantKey('school', $a), function () use ($a, $ministry, $legacy): void {
            foreach ([null, $legacy->id] as $id) {
                GovMinistrySchoolStatsDaily::factory()->create(['ministry_id' => $ministry, 'school_id' => $a, 'date' => '2026-10-10', 'generation_id' => $id]);
            }
        });
        $this->assertSame([], $this->history($ministry, $a));
        $this->job()->run(new DateTimeImmutable('2026-10-12'));
        $this->assertSame(['2026-10-11' => 4], $this->history($ministry, $a));
        $this->assertSame(3, $this->schoolRows($a), 'legacy custody is retained without promotion');
    }

    /** F3: the dashboard's latestVisible costs a constant number of SQL round trips however long the accepted lineage grows. */
    public function test_latest_visible_costs_a_constant_number_of_round_trips_over_a_growing_lineage(): void
    {
        [$a, $b, $ministry] = $this->world();
        $other = Ministry::factory()->create()->id;
        $base = new DateTimeImmutable('2025-01-01');
        $day = fn (int $n): string => $base->modify('+'.($n - 1).' days')->format('Y-m-d');
        $built = 0;
        $queries = [];
        foreach ([1, 30, 365] as $target) {
            for (; $built < $target; $built++) {
                $date = $day($built + 1);
                $this->appendGeneration('replace_window', null, $date, $date, [[$a, $ministry, $date, $built + 1], [$b, $ministry, $date, $built + 1]]);
            }
            if ($target === 1) {
                // The tenant SQL guard probes the catalog once per process for every relation name it first sees (here the CTE).
                $this->measuredLatest($ministry, $a);
            }
            [$row, $count] = $this->measuredLatest($ministry, $a);
            $this->assertSame($target, $row->staff_active_count);
            $this->assertSame($row->id, $this->stepwiseLatest($ministry, $a)->id);
            $queries[$target] = $count;
        }
        fwrite(STDOUT, 'F3 latestVisible SELECT round trips by accepted generations '.json_encode($queries, JSON_THROW_ON_ERROR)."\n");
        $this->assertSame([1, 30, 365], array_keys($queries));
        $this->assertSame(1, count(array_unique($queries)), 'round trips do not grow with lineage length: '.json_encode($queries));
        $this->assertLessThanOrEqual(3, $queries[365]);

        // Newest all-school window replaces d364..d365 even though school A is absent from it; rows outside the declared
        // window, of another ministry or of an incomplete source never become visible.
        $this->appendGeneration('replace_window', null, $day(364), $day(365), [
            [$b, $ministry, $day(365), 1000], [$a, $ministry, $day(366), 9999], [$a, $other, $day(365), 8888], [$a, $ministry, $day(364), 7777, 'partial'],
        ]);
        $this->assertSame(363, $this->measuredLatest($ministry, $a)[0]->staff_active_count, 'absence is authoritative inside the window');
        $this->assertSame(1000, $this->measuredLatest($ministry, $b)[0]->staff_active_count);
        $this->assertSame(8888, $this->measuredLatest($other, $a)[0]->staff_active_count, 'the other ministry only sees its own row');

        // A school-scoped replacement for B covers d362..d365 with only an incomplete row: B falls back to d361 and A is untouched.
        $this->appendGeneration('replace_school_window', $b, $day(362), $day(365), [[$b, $ministry, $day(362), 5555, 'missing']]);
        [$latestB, $countB] = $this->measuredLatest($ministry, $b);
        $this->assertSame(361, $latestB->staff_active_count);
        $this->assertSame(363, $this->measuredLatest($ministry, $a)[0]->staff_active_count);
        $this->assertLessThanOrEqual(3, $countB);
        foreach ([[$ministry, $a], [$ministry, $b], [$other, $a], [$ministry, (string) Str::uuid7()]] as [$m, $s]) {
            $this->assertSame($this->stepwiseLatest($m, $s)?->id, $this->measuredLatest($m, $s)[0]?->id);
        }
    }

    public function test_latest_visible_has_no_row_before_the_first_publication(): void
    {
        [$a, , $ministry] = $this->world();
        $this->assertNull($this->acceptedHead());
        $this->assertNull($this->measuredLatest($ministry, $a)[0]);
    }

    public function test_latest_visible_refuses_cyclic_missing_and_unverified_ancestry_like_the_stepwise_reader(): void
    {
        [$a, , $ministry] = $this->world();
        $ids = [];
        foreach ([1, 2, 3] as $n) {
            $date = '2026-10-0'.$n;
            $ids[$n] = $this->appendGeneration('replace_window', null, $date, $date, [[$a, $ministry, $date, $n]]);
        }
        $admin = DB::connection('fixture_admin');
        $table = (new GovProjectionGeneration)->getTable();
        $corrupt = function (string $set, array $bindings, callable $assert) use ($admin, $table, $ids): void {
            $admin->unprepared("ALTER TABLE {$table} DISABLE TRIGGER gov_daily_generation_immutable");
            $original = $admin->selectOne("SELECT base_generation_id, status, publication_mode FROM {$table} WHERE id = ?", [$ids[1]]);
            $admin->update("UPDATE {$table} SET {$set} WHERE id = ?", [...$bindings, $ids[1]]);
            try {
                $assert();
            } finally {
                $admin->update("UPDATE {$table} SET base_generation_id = ?, status = ?, publication_mode = ? WHERE id = ?",
                    [$original->base_generation_id, $original->status, $original->publication_mode, $ids[1]]);
                $admin->unprepared("ALTER TABLE {$table} ENABLE TRIGGER gov_daily_generation_immutable");
            }
        };
        $refused = function (string $message) use ($a, $ministry): void {
            $errors = [];
            foreach ([fn () => $this->measuredLatest($ministry, $a), fn () => $this->stepwiseLatest($ministry, $a)] as $read) {
                try {
                    $read();
                    $this->fail('Corrupt lineage must be refused.');
                } catch (\LogicException $e) {
                    $errors[] = $e->getMessage();
                }
            }
            $this->assertSame([$message, $message], $errors);
        };
        $this->assertSame(3, $this->measuredLatest($ministry, $a)[0]->staff_active_count);
        $corrupt('base_generation_id = ?', [$ids[3]], fn () => $refused('Daily publication lineage contains a cycle.'));
        $corrupt('status = ?', ['building'], fn () => $refused('Daily publication lineage is not verified.'));
        $corrupt('publication_mode = ?', ['append'], fn () => $refused('Daily publication lineage is not verified.'));
        $missing = (string) Str::uuid7();
        $corrupt('base_generation_id = ?', [$missing], function () use ($a, $ministry): void {
            foreach ([fn () => $this->measuredLatest($ministry, $a), fn () => $this->stepwiseLatest($ministry, $a)] as $read) {
                try {
                    $read();
                    $this->fail('Missing ancestry must be refused.');
                } catch (ModelNotFoundException $e) {
                    $this->assertSame([GovProjectionGeneration::class], [$e->getModel()]);
                }
            }
        });
        $this->assertSame(3, $this->measuredLatest($ministry, $a)[0]->staff_active_count);
    }

    public function test_runtime_reader_pins_old_head_while_publication_switches(): void
    {
        [, $b, $ministry] = $this->world();
        $this->job()->run(new DateTimeImmutable('2026-10-12'), IncrementalWindow::backfill(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10')));
        $reader = $this->worker('pinned-reader', ['read' => ['school' => $b, 'ministry' => $ministry], 'pause' => 'reader-head']);
        $this->paused('pinned-reader', $reader);
        $old = $this->acceptedHead();
        $this->staff = 9;
        $this->job()->run(new DateTimeImmutable('2026-10-12'), IncrementalWindow::backfill(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10')));
        $this->assertNotSame($old, $this->acceptedHead());
        touch($this->barrier.'/pinned-reader.release');
        $this->assertSame(8, $this->workerResult($reader)['dashboard']['students_active_count']);
        $this->assertSame(9, $this->visible($ministry)[$b]);
    }

    public function test_sigkill_before_publication_rolls_back_completion_and_keeps_the_old_head(): void
    {
        [$a, $b, $ministry] = $this->world();
        $window = IncrementalWindow::backfill(new DateTimeImmutable('2026-10-10'), new DateTimeImmutable('2026-10-10'));
        $this->job()->run(new DateTimeImmutable('2026-10-12'), $window);
        $old = $this->acceptedHead();
        $worker = $this->worker('before-publication', ['pause' => 'publication-transaction', 'staff' => 9]);
        $this->paused('before-publication', $worker);
        $this->assertSame($old, $this->acceptedHead());
        $this->assertSame([$a => 4, $b => 4], $this->visible($ministry));
        $worker->signal(9);
        $worker->wait();
        $this->assertSame(9, $worker->getTermSignal());
        $this->assertSame($old, $this->acceptedHead());
        $this->expireLease();
        $this->assertSame(0, $this->workerResult($this->worker('publish-recovery', ['staff' => 9]))['count']);
        $this->assertSame([$a => 9, $b => 9], $this->visible($ministry));
    }

    public function test_sigkill_after_publication_keeps_new_head_and_replay_cannot_mutate_it(): void
    {
        [$a, $b, $ministry] = $this->world();
        $worker = $this->worker('after-publication', ['pause' => 'publication-committed']);
        $this->paused('after-publication', $worker);
        $published = $this->acceptedHead();
        $this->assertNotNull($published);
        $worker->signal(9);
        $worker->wait();
        $this->assertSame(9, $worker->getTermSignal());
        $this->assertSame([$a => 4, $b => 4], $this->visible($ministry));
        foreach ([
            fn () => $this->platform(fn () => GovProjectionPublication::query()->whereKey('daily_stats')->update(['generation_id' => $published])),
            fn () => $this->platform(fn () => GovProjectionGeneration::query()->whereKey($published)->update(['checkpoint' => null])),
            fn () => app(TenantContext::class)->runFor(new TenantKey('school', $a), fn () => GovMinistrySchoolStatsDaily::query()->where('gov_ministry_school_stats_daily.school_id', $a)->update(['staff_active_count' => 99])),
        ] as $replay) {
            try {
                DB::transaction($replay);
                $this->fail('Published custody must be immutable.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('daily', strtolower($e->getMessage()));
            }
        }
        $this->assertSame($published, $this->acceptedHead());
        $this->assertSame([$a => 4, $b => 4], $this->visible($ministry));
    }

    public function test_unused_publication_schema_rolls_back_and_reapplies(): void
    {
        $this->world();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_000000_publish_daily_projection_snapshots.php';
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $migration->down());
        $this->assertFalse(Schema::hasTable('gov_projection_publications'));
        DB::transaction(fn () => $migration->up());
        $this->assertNull($this->acceptedHead());
    }

    public function test_pending_custody_refuses_publication_rollback(): void
    {
        $this->world();
        $this->platform(fn () => GovProjectionGeneration::query()->create(['kind' => 'daily_stats', 'status' => 'pending',
            'window_from' => '2026-10-10', 'window_to' => '2026-10-10', 'high_water_mark' => now('UTC')]));
        $this->assertPublicationRollbackRefused();
    }

    public function test_published_custody_refuses_publication_rollback(): void
    {
        $this->world();
        $this->job()->run(new DateTimeImmutable('2026-10-12'));
        $head = $this->acceptedHead();
        $this->assertPublicationRollbackRefused();
        $this->assertSame($head, $this->acceptedHead());
    }

    private function assertPublicationRollbackRefused(): void
    {
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_000000_publish_daily_projection_snapshots.php';
        try {
            DB::transaction(fn () => $migration->down());
            $this->fail('Pending/published custody must survive rollback.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Retain generation custody', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable('gov_projection_publications'));
    }

    private function acceptedHead(): ?string
    {
        return $this->platform(fn () => GovProjectionPublication::query()->whereKey('daily_stats')->sole()->generation_id);
    }

    /**
     * Accept one more generation the way publication does (rows first, then the immutable published generation, then the
     * pointer advancing from its parent), with explicit rows: [school, ministry, date, staff, completeness = 'complete'].
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: int, 4?: string}>  $rows
     */
    private function appendGeneration(string $mode, ?string $scope, string $from, string $to, array $rows): string
    {
        $id = (string) Str::uuid7();
        foreach ($rows as $row) {
            [$school, $ministry, $date, $staff] = $row;
            app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => GovMinistrySchoolStatsDaily::factory()->create([
                'ministry_id' => $ministry, 'school_id' => $school, 'date' => $date, 'staff_active_count' => $staff, 'generation_id' => $id,
                'source_provenance' => ['completeness' => $row[4] ?? 'complete'],
            ]));
        }
        $base = $this->acceptedHead();
        $this->platform(function () use ($id, $mode, $scope, $from, $to, $base): void {
            GovProjectionGeneration::query()->create(['id' => $id, 'kind' => 'daily_stats', 'status' => 'complete', 'window_from' => $from,
                'window_to' => $to, 'high_water_mark' => now('UTC'), 'published_at' => now('UTC'), 'publication_mode' => $mode,
                'scope_school_id' => $scope, 'base_generation_id' => $base]);
            GovProjectionPublication::query()->whereKey('daily_stats')->update(['generation_id' => $id]);
        });

        return $id;
    }

    /** @return array{0: ?GovMinistrySchoolStatsDaily, 1: int} the latest accepted row and the SQL statements it took */
    private function measuredLatest(string $ministry, string $school): array
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($ministry, $school): array {
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $row = GovMinistrySchoolStatsDaily::latestVisible($ministry, $school);
                $statements = array_column(DB::getQueryLog(), 'query');
            } finally {
                DB::disableQueryLog();
            }
            $this->assertSame([], array_filter($statements, fn (string $sql): bool => preg_match('/^\s*(select|with)\b/i', $sql) !== 1),
                'the read issues only SELECT statements');

            return [$row, count($statements)];
        });
    }

    /** Reference semantics: the stepwise accepted-snapshot reader. */
    private function stepwiseLatest(string $ministry, string $school): ?GovMinistrySchoolStatsDaily
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school),
            fn () => GovMinistrySchoolStatsDaily::visibleRows($ministry, $school)[0] ?? null);
    }

    private function history(string $ministry, string $school): array
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($ministry, $school): array {
            $out = [];
            foreach (GovMinistrySchoolStatsDaily::visibleRows($ministry, $school) as $row) {
                $out[$row->date->toDateString()] = $row->staff_active_count;
            }

            return $out;
        });
    }

    public function test_unused_lease_schema_rolls_back_and_reapplies(): void
    {
        $this->world();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_16_210000_lease_daily_projection_generations.php';
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $migration->down());
        $this->assertFalse(Schema::hasColumn('gov_projection_generations', 'lease_token'));
        DB::transaction(fn () => $migration->up());
        $this->assertTrue(Schema::hasColumn('gov_projection_generations', 'lease_expires_at'));
    }

    public function test_used_fences_retain_custody_on_rollback(): void
    {
        $this->world();
        $this->job()->run(new DateTimeImmutable('2026-10-12'));
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_16_210000_lease_daily_projection_generations.php';
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            $this->fail('Used fences must survive rollback.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Retain generation custody', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('gov_projection_generations', 'lease_token'));
        $this->assertNotNull($this->generation()->lease_token);
    }

    public function test_membership_changes_before_first_checkpoint_do_not_change_the_prepared_snapshot(): void
    {
        [$a, $b, $ministry] = $this->world();
        $c = $this->additionalSchool($ministry);
        $old = $this->worker('before-checkpoint', ['pause' => 'facts:'.$a.':2026-10-10']);
        $this->paused('before-checkpoint', $old);
        $this->assertNull($this->generation()->checkpoint);
        $this->assertSame([$a, $b], $this->generation()->school_ids_snapshot);
        $this->assertGenerationUnlocked();
        $old->signal(9);
        $old->wait();
        $this->expireLease();
        $this->assertSame(2, $this->workerResult($this->worker('changed-before', ['schools' => [$b, $c]]))['count']);
        $this->assertSame([$a, $b], $this->generation()->school_ids_snapshot);
        $this->assertSame(1, $this->schoolRows($a), 'removed school stays in this generation');
        $this->assertSame(0, $this->schoolRows($c), 'new school belongs to a later generation');
        $this->assertStringNotContainsString('directory', (string) file_get_contents($this->barrier.'/changed-before.events'));
    }

    public function test_membership_changes_after_checkpoint_do_not_drop_remaining_schools_or_add_new_ones(): void
    {
        [$a, $b, $ministry] = $this->world();
        $c = $this->additionalSchool($ministry);
        $old = $this->worker('after-checkpoint', ['pause' => 'facts:'.$b.':2026-10-10']);
        $this->paused('after-checkpoint', $old);
        $this->assertSame(['last_school' => $a], $this->generation()->checkpoint);
        $old->signal(9);
        $old->wait();
        $this->expireLease();
        $this->assertSame(1, $this->workerResult($this->worker('changed-after', ['schools' => [$c]]))['count']);
        $this->assertSame([$a, $b], $this->generation()->school_ids_snapshot);
        $this->assertSame(1, $this->schoolRows($b));
        $this->assertSame(0, $this->schoolRows($c));
        $events = (string) file_get_contents($this->barrier.'/changed-after.events');
        $this->assertStringNotContainsString('directory', $events);
        $this->assertStringNotContainsString('facts:'.$a, $events);
    }

    public function test_kill_during_lazy_snapshot_preparation_publishes_no_partial_membership(): void
    {
        [$a, $b, $ministry] = $this->world();
        $c = $this->additionalSchool($ministry);
        $old = $this->worker('preparing', ['pause' => 'directory:partial']);
        $this->paused('preparing', $old);
        $this->assertNull($this->generation()->school_ids_snapshot);
        $this->assertNull($this->generation()->checkpoint);
        $this->assertSame(0, $this->schoolRows($a));
        $this->assertGenerationUnlocked();
        $old->signal(9);
        $old->wait();
        $this->expireLease();
        $this->assertSame(2, $this->workerResult($this->worker('prepared-next', ['schools' => [$c, $b]]))['count']);
        $this->assertSame([$b, $c], $this->generation()->school_ids_snapshot);
        $this->assertSame(0, $this->schoolRows($a));
    }

    public function test_stale_snapshot_writer_cannot_overwrite_a_successors_snapshot(): void
    {
        [$a, $b] = $this->world();
        $old = $this->worker('stale-snapshot', ['schools' => [$a], 'pause' => 'directory:partial']);
        $this->paused('stale-snapshot', $old);
        $this->expireLease();
        $next = $this->worker('new-snapshot', ['schools' => [$b], 'pause' => 'facts:'.$b.':2026-10-10']);
        $this->paused('new-snapshot', $next);
        $before = $this->generation()->getAttributes();
        $this->assertSame([$b], $this->generation()->school_ids_snapshot);
        touch($this->barrier.'/stale-snapshot.release');
        $this->assertTrue($this->workerResult($old)['lost']);
        $this->assertSame($before, $this->generation()->getAttributes());
        $this->assertSame(0, $this->schoolRows($a));
        touch($this->barrier.'/new-snapshot.release');
        $this->assertSame(1, $this->workerResult($next)['count']);
    }

    public function test_lazy_directory_outage_keeps_snapshot_null_and_resume_can_prepare_it(): void
    {
        [$a, $b] = $this->world();
        $directory = $this->createMock(LifecycleSchoolDirectory::class);
        $directory->method('schoolIds')->willReturnCallback(function () use ($a): iterable {
            $this->assertSame(0, DB::transactionLevel());
            yield $a;
            throw new CapabilityUnavailable('platform.lifecycle_school_directory.school_ids', 'platform', 'directory outage');
        });
        $this->app->instance(LifecycleSchoolDirectory::class, $directory);
        try {
            $this->job()->run(new DateTimeImmutable('2026-10-12'));
            $this->fail('Partial enumeration must not succeed.');
        } catch (CapabilityUnavailable) {
        }
        $this->assertNull($this->generation()->school_ids_snapshot);
        $this->assertNull($this->generation()->checkpoint);
        $this->assertSame(0, $this->schoolRows($a));
        $this->assertSame(1, $this->workerResult($this->worker('directory-recovered', ['schools' => [$b]]))['count']);
        $this->assertSame([$b], $this->generation()->school_ids_snapshot);
    }

    public function test_stale_snapshot_writer_cannot_change_a_completed_generation(): void
    {
        [$a, $b] = $this->world();
        $old = $this->worker('completed-snapshot-old', ['schools' => [$a], 'pause' => 'directory:partial']);
        $this->paused('completed-snapshot-old', $old);
        $this->expireLease();
        $this->assertSame(1, $this->workerResult($this->worker('completed-snapshot-new', ['schools' => [$b]]))['count']);
        $before = $this->generation()->getAttributes();
        touch($this->barrier.'/completed-snapshot-old.release');
        $this->assertTrue($this->workerResult($old)['lost']);
        $this->assertSame($before, $this->generation()->getAttributes());
        $this->assertSame(['complete', [$b]], [$this->generation()->status, $this->generation()->school_ids_snapshot]);
        $this->assertSame(0, $this->schoolRows($a));
    }

    public function test_legacy_checkpoint_without_snapshot_requires_owner_resolution(): void
    {
        [$a] = $this->world();
        $legacy = $this->platform(fn () => GovProjectionGeneration::query()->create([
            'kind' => RebuildMinistryStatsDailyJob::KIND, 'status' => 'building', 'window_from' => '2026-10-10',
            'window_to' => '2026-10-10', 'high_water_mark' => now('UTC'), 'checkpoint' => ['last_school' => $a],
        ]));
        $directory = $this->createMock(LifecycleSchoolDirectory::class);
        $directory->expects($this->never())->method('schoolIds');
        $this->app->instance(LifecycleSchoolDirectory::class, $directory);
        try {
            $this->job()->run(new DateTimeImmutable('2026-10-12'));
            $this->fail('Historical membership cannot be invented.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('original membership requires owner resolution', $e->getMessage());
        }
        $legacy->refresh();
        $this->assertSame(['building', ['last_school' => $a], null], [$legacy->status, $legacy->checkpoint, $legacy->school_ids_snapshot]);
    }

    public function test_unused_snapshot_schema_rolls_back_and_reapplies(): void
    {
        $this->world();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_16_220000_snapshot_daily_generation_schools.php';
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $migration->down());
        $this->assertFalse(Schema::hasColumn('gov_projection_generations', 'school_ids_snapshot'));
        DB::transaction(fn () => $migration->up());
        $this->assertTrue(Schema::hasColumn('gov_projection_generations', 'school_ids_snapshot'));
    }

    public function test_used_snapshot_retains_custody_on_rollback(): void
    {
        $this->world();
        $this->job()->run(new DateTimeImmutable('2026-10-12'));
        $snapshot = $this->generation()->school_ids_snapshot;
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_16_220000_snapshot_daily_generation_schools.php';
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            $this->fail('Used snapshot must survive rollback.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Retain generation custody', $e->getMessage());
        }
        $this->assertSame($snapshot, $this->generation()->school_ids_snapshot);
    }

    private function additionalSchool(string $ministry): string
    {
        $school = (string) Str::uuid7();
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ChangeSchoolJurisdiction::class)
            ->execute(schoolId: $school, newMinistryId: $ministry, actorId: $actor, effectiveFrom: '2026-01-01'));

        return $school;
    }

    private function generation(): GovProjectionGeneration
    {
        return $this->platform(fn () => GovProjectionGeneration::query()->sole());
    }

    private function expireLease(): void
    {
        // Advance the persisted expiry, not PHP's clock; PostgreSQL is the protocol's clock authority.
        $this->platform(fn () => GovProjectionGeneration::query()->where('status', 'building')
            ->update(['lease_expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]));
    }

    private function assertGenerationUnlocked(): void
    {
        $this->platform(fn () => DB::transaction(function (): void {
            $this->assertNotNull(GovProjectionGeneration::query()->lock('FOR UPDATE NOWAIT')->sole());
        }));
    }

    private function schoolRows(string $school): int
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => GovMinistrySchoolStatsDaily::query()
            ->where('gov_ministry_school_stats_daily.school_id', $school)->count());
    }

    private function worker(string $slot, array $options = []): Process
    {
        if ($this->barrier === null) {
            $this->barrier = storage_path('framework/testing/daily-'.Str::uuid7());
            mkdir($this->barrier, 0o700, true);
        }
        $config = $this->barrier.'/'.$slot.'.json';
        file_put_contents($config, json_encode($options + ['schools' => $this->schools, 'barrier' => $this->barrier], JSON_THROW_ON_ERROR));
        $worker = new Process([PHP_BINARY, __DIR__.'/Fixtures/daily-generation-worker.php', $config, $slot], timeout: 25);
        $worker->start();
        $this->workers[] = $worker;

        return $worker;
    }

    private function paused(string $slot, Process $worker): void
    {
        $this->await(fn (): bool => is_file($this->barrier.'/'.$slot.'.paused'), $worker);
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
    }

    private function await(callable $ready, Process ...$workers): void
    {
        $until = microtime(true) + 15;
        while (! $ready()) {
            $running = false;
            $output = '';
            foreach ($workers as $worker) {
                $running = $worker->isRunning() || $running;
                $output .= $worker->getErrorOutput().$worker->getOutput();
            }
            if (! $running || microtime(true) > $until) {
                $this->fail('Daily worker barrier failed: '.$output);
            }
            usleep(10_000);
        }
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('government_runtime', $result['login']);
        fwrite(STDOUT, 'Daily projection worker '.json_encode($result, JSON_THROW_ON_ERROR)."\n");

        return $result;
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
                    'source_provenance' => ['completeness' => $this->test->completeness, 'revision' => $this->test->sourceRevision,
                        'as_of' => $day, 'generation' => $this->test->sourceGeneration]];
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
