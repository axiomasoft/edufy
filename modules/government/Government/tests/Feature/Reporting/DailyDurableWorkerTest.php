<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\Ministry;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Jobs\DispatchDailyStatsRebuild;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/** Actual production artisan processes and Government runtime SQL; source IO is an explicit component fixture. */
final class DailyDurableWorkerTest extends ServiceTestCase
{
    /** The killed worker holds a short lease (env override) so natural expiry is exercised in seconds, not 60s. */
    private const int KILL_LEASE_SECONDS = 2;

    private array $processes = [];

    private array $schools = [];

    private string $barrier;

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if ($process->isRunning()) {
                $process->stop(0, 9);
            }
        }
        if (isset($this->barrier)) {
            foreach (glob($this->barrier.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->barrier);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_dispatch_commits_before_work_and_deduplicates_without_losing_distinct_pending_windows(): void
    {
        $this->world();
        $a = $this->dispatch('first');
        $same = $this->dispatch('first');
        $b = $this->dispatch('second', '2026-10-09');
        $this->assertSame($a->id, $same->id);
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame(['pending', 0, null, null], [$a->status, $a->attempts, $a->lease_token, $a->school_ids_snapshot]);
        $this->assertSame(0, $this->rows());
        // A different process observes the committed request after the admitting call has returned.
        $this->finished($this->console('step-1', ['government:daily-stats:work', '--once']), 0, '1 row(s) committed');
        $this->assertSame('pending', $b->refresh()->status);
        $duplicate = $this->console('duplicate', ['government:daily-stats:dispatch', 'second', '--from=2026-10-09', '--to=2026-10-10']);
        $this->finished($duplicate, 0, $b->id);
        $this->assertSame(2, GovProjectionGeneration::query()->count());
        $this->finished($this->console('step-2', ['government:daily-stats:work', '--once']), 0, '1 row(s) committed');
        $this->assertSame('complete', $a->refresh()->status);
        $this->assertSame($a->id, $this->dispatch('first')->id, 'completed duplicates must not create another generation');
        for ($i = 0; $i < 4; $i++) {
            $this->finished($this->console('backfill-'.$i, ['government:daily-stats:work', '--once']), 0, '1 row(s) committed');
        }
        $this->assertSame(['complete', ['last_school' => $this->schools[1]]], [$b->refresh()->status, $b->checkpoint]);
        $this->finished($this->console('idle', ['government:daily-stats:work', '--once']), 0, 'idle');
        $this->assertSame(2, GovProjectionGeneration::query()->count(), 'an idle production worker cannot invent an intent');
    }

    public function test_concurrent_production_dispatchers_admit_one_duplicate_and_retain_distinct_requests(): void
    {
        $this->world();
        $workers = [];
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:daily_stats:claim']);
        try {
            foreach (['a' => 'same', 'b' => 'same', 'c' => 'distinct'] as $slot => $key) {
                $workers[$slot] = $this->console($slot, ['government:daily-stats:dispatch', $key, '--from=2026-10-10', '--to=2026-10-10']);
            }
            foreach ($workers as $slot => $process) {
                $this->await(function () use ($slot): bool {
                    DB::select('SELECT pg_stat_clear_snapshot()');

                    return (bool) DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock') AS waiting", ['edufy-console-'.$slot])->waiting;
                }, $process);
            }
        } finally {
            DB::commit();
        }
        foreach ($workers as $process) {
            $this->finished($process);
        }
        $this->assertSame(trim($workers['a']->getOutput()), trim($workers['b']->getOutput()));
        $this->assertNotSame(trim($workers['a']->getOutput()), trim($workers['c']->getOutput()));
        $this->assertSame(2, GovProjectionGeneration::query()->where('status', 'pending')->count());
        $this->assertSame(0, $this->rows());
    }

    public function test_concurrent_production_workers_claim_only_one_intent_and_keep_pending_custody(): void
    {
        $this->world();
        $a = $this->dispatch('first');
        $pending = $this->dispatch('second');
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:daily_stats:claim']);
        try {
            $one = $this->console('one', ['government:daily-stats:work', '--once'], ['pause' => 'directory']);
            $two = $this->console('two', ['government:daily-stats:work', '--once'], ['pause' => 'directory']);
            foreach (['one' => $one, 'two' => $two] as $slot => $process) {
                $this->await(function () use ($slot): bool {
                    DB::select('SELECT pg_stat_clear_snapshot()');

                    return (bool) DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock') AS waiting", ['edufy-console-'.$slot])->waiting;
                }, $process);
            }
        } finally {
            DB::commit();
        }
        $this->await(fn (): bool => is_file($this->barrier.'/one.paused') || is_file($this->barrier.'/two.paused'), $one, $two);
        $winner = is_file($this->barrier.'/one.paused') ? 'one' : 'two';
        $this->finished($winner === 'one' ? $two : $one, 0, 'idle');
        $this->assertSame(['building', 1], [$a->refresh()->status, $a->attempts]);
        $this->assertSame(['pending', 0], [$pending->refresh()->status, $pending->attempts]);
        $this->unlocked();
        $this->finished($this->console('admit-busy', ['government:daily-stats:dispatch', 'first', '--from=2026-10-10', '--to=2026-10-10']), 0, $a->id);
        $this->finished($this->console('distinct-busy', ['government:daily-stats:dispatch', 'third', '--from=2026-10-09', '--to=2026-10-10']));
        $this->assertSame(2, GovProjectionGeneration::query()->where('status', 'pending')->count());
        touch($this->barrier.'/'.$winner.'.release');
        $this->finished($winner === 'one' ? $one : $two, 0, '1 row(s) committed');
        $this->assertSame(1, $this->rows());
        $this->assertNull($a->refresh()->lease_expires_at);
    }

    public function test_production_sigkill_after_checkpoint_and_restart_reuse_the_committed_snapshot(): void
    {
        $this->world();
        $generation = $this->dispatch('kill', '2026-10-09');
        $old = $this->console('killed', ['government:daily-stats:work'], ['pause' => 'checkpoint'], ['GOVERNMENT_REPORTING_LEASE_SECONDS' => (string) self::KILL_LEASE_SECONDS]);
        $this->paused('killed', $old);
        $this->assertEquals(['last_school' => null, 'school' => $this->schools[0], 'last_date' => '2026-10-09'], $generation->refresh()->checkpoint);
        $this->assertSame($this->schools, $generation->school_ids_snapshot);
        $this->assertSame(1, $this->rows());
        $this->unlocked();
        $old->signal(9);
        $old->wait();
        $this->assertSame(9, $old->getTermSignal());
        fwrite(STDOUT, "Daily stats production worker SIGKILL: signal=9, committed checkpoint retained.\n");
        $this->finished($this->console('busy', ['government:daily-stats:work', '--once']), 0, 'idle');
        $token = $generation->lease_token;
        // This kill/restart case lets the short env-overridden lease (same code path) expire naturally. Other stale-token cases advance stored expiry.
        $until = microtime(true) + self::KILL_LEASE_SECONDS + 5;
        while (! DB::selectOne('SELECT lease_expires_at <= clock_timestamp() AS expired FROM gov_projection_generations WHERE id = ?', [$generation->id])->expired) {
            if (microtime(true) > $until) {
                $this->fail('Production database lease did not expire in 65 seconds.');
            }
            usleep(100_000);
        }
        fwrite(STDOUT, "Daily stats production worker lease expired naturally (60 seconds); no expiry mutation.\n");
        for ($i = 0; $i < 3; $i++) {
            $this->finished($this->console('restart-'.$i, ['government:daily-stats:work', '--once'], ['schools' => []]), 0, '1 row(s) committed');
        }
        $this->assertSame(['complete', 4, ['last_school' => $this->schools[1]]], [$generation->refresh()->status, $generation->attempts, $generation->checkpoint]);
        $this->assertNotSame($token, $generation->lease_token);
        $this->assertSame(4, $this->rows());
        $events = (string) file_get_contents($this->barrier.'/restart-0.events');
        $this->assertStringNotContainsString('directory', $events);
        $this->assertStringNotContainsString('facts:'.$this->schools[0].':2026-10-09', $events);
    }

    public function test_continuous_production_worker_drains_distinct_requests_without_a_dispatcher_remaining_alive(): void
    {
        $this->world();
        $first = $this->dispatch('continuous-first');
        $second = $this->dispatch('continuous-second');
        $worker = $this->console('continuous', ['government:daily-stats:work']);
        $this->await(fn (): bool => $second->refresh()->status === 'complete' && substr_count($worker->getOutput(), '1 row(s) committed') === 4, $worker);
        $this->assertTrue($worker->isRunning());
        $this->assertSame('complete', $first->refresh()->status);
        $this->assertSame(2, GovProjectionGeneration::query()->count());
        $this->assertSame(4, $this->rows());
        $worker->signal(9);
        $worker->wait();
        $this->assertSame(9, $worker->getTermSignal());
        $this->assertSame(4, substr_count($worker->getOutput(), '1 row(s) committed'));
        fwrite(STDOUT, "Daily stats continuous production worker drained two distinct intents in four bounded steps; signal=9 on stop.\n");
    }

    public function test_nightly_console_admission_is_idempotent_and_zero_row_steps_are_still_bounded(): void
    {
        $this->world();
        $this->finished($this->console('nightly-1', ['government:daily-stats:dispatch']));
        $this->finished($this->console('nightly-2', ['government:daily-stats:dispatch']));
        $generation = GovProjectionGeneration::query()->sole();
        $utc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->assertSame('nightly:'.$utc->format('Y-m-d'), $generation->request_key);
        $this->assertSame($utc->modify('-1 day')->format('Y-m-d'), $generation->window_from->toDateString());
        $schools = [(string) Str::uuid7(), (string) Str::uuid7()];
        sort($schools, SORT_STRING);
        // No local jurisdiction for either school, hence no source facts/rows. The work bound counts school/day steps.
        $this->finished($this->console('zero-1', ['government:daily-stats:work', '--once'], ['schools' => $schools]), 0, '0 row(s) committed');
        $this->assertSame(['building', ['last_school' => $schools[0]]], [$generation->refresh()->status, $generation->checkpoint]);
        $this->finished($this->console('zero-2', ['government:daily-stats:work', '--once'], ['schools' => []]), 0, '0 row(s) committed');
        $this->assertSame(['complete', $schools, ['last_school' => $schools[1]]], [$generation->refresh()->status, $generation->school_ids_snapshot, $generation->checkpoint]);
    }

    public function test_sigkill_after_production_dispatch_commit_cannot_lose_the_admitted_request(): void
    {
        $this->world();
        $admitter = $this->console('admitter-killed', ['government:daily-stats:dispatch', 'admitted', '--from=2026-10-10', '--to=2026-10-10'], ['pause' => 'admitted']);
        $this->paused('admitter-killed', $admitter);
        $generation = GovProjectionGeneration::query()->sole();
        $this->assertSame(['pending', 'admitted', 0], [$generation->status, $generation->request_key, $this->rows()]);
        $admitter->signal(9);
        $admitter->wait();
        $this->assertSame(9, $admitter->getTermSignal());
        fwrite(STDOUT, "Daily stats production dispatcher SIGKILL: signal=9, committed intent retained.\n");
        $this->finished($this->console('admitted-retry', ['government:daily-stats:dispatch', 'admitted', '--from=2026-10-10', '--to=2026-10-10']), 0, $generation->id);
        $this->finished($this->console('admitted-worker', ['government:daily-stats:work', '--once']), 0, '1 row(s) committed');
        $this->assertSame(1, GovProjectionGeneration::query()->count());
    }

    public function test_production_directory_outage_and_stale_error_preserve_retryable_custody(): void
    {
        $this->world();
        $generation = $this->dispatch('outage');
        $outage = $this->console('outage', ['government:daily-stats:work', '--once'], ['pause' => 'directory:partial', 'fail' => true]);
        $this->paused('outage', $outage);
        $this->unlocked();
        touch($this->barrier.'/outage.release');
        $this->finished($outage, 1, 'Fixture source unavailable');
        $this->assertSame(['building', null, null], [$generation->refresh()->status, $generation->school_ids_snapshot, $generation->checkpoint]);
        $this->assertNotNull($generation->last_error);
        $this->assertNull($generation->lease_expires_at);
        $old = $this->console('stale-error', ['government:daily-stats:work', '--once'], ['pause' => 'facts:'.$this->schools[0].':2026-10-10', 'fail' => true]);
        $this->paused('stale-error', $old);
        $this->expire();
        $this->finished($this->console('recover-1', ['government:daily-stats:work', '--once']), 0, '1 row(s) committed');
        $this->finished($this->console('recover-2', ['government:daily-stats:work', '--once']), 0, '1 row(s) committed');
        $before = $generation->refresh()->getAttributes();
        touch($this->barrier.'/stale-error.release');
        $this->finished($old, 1, 'Fixture source unavailable');
        $this->assertSame($before, $generation->refresh()->getAttributes());
        $this->assertSame(['complete', null], [$generation->status, $generation->last_error]);
    }

    public function test_stale_production_worker_cannot_write_after_takeover_or_completion(): void
    {
        $this->world();
        $generation = $this->dispatch('stale');
        $phase = 'facts:'.$this->schools[0].':2026-10-10';
        $old = $this->console('old', ['government:daily-stats:work', '--once'], ['pause' => $phase]);
        $this->paused('old', $old);
        $this->unlocked();
        $this->expire();
        $next = $this->console('next', ['government:daily-stats:work', '--once'], ['pause' => $phase, 'staff' => 9]);
        $this->paused('next', $next);
        $before = $generation->refresh()->getAttributes();
        touch($this->barrier.'/old.release');
        $this->finished($old, 1, 'live building lease');
        $this->assertSame($before, $generation->refresh()->getAttributes());
        $this->assertSame(0, $this->rows());
        touch($this->barrier.'/next.release');
        $this->finished($next, 0, '1 row(s) committed');
        $last = $this->console('old-final', ['government:daily-stats:work', '--once'], ['pause' => 'facts:'.$this->schools[1].':2026-10-10']);
        $this->paused('old-final', $last);
        $this->expire();
        $this->finished($this->console('finish', ['government:daily-stats:work', '--once'], ['staff' => 9]), 0, '1 row(s) committed');
        $before = $generation->refresh()->getAttributes();
        touch($this->barrier.'/old-final.release');
        $this->finished($last, 1, 'live building lease');
        $this->assertSame($before, $generation->refresh()->getAttributes());
        $this->assertSame('complete', $generation->status);
        foreach ($this->schools as $school) {
            $this->assertSame(9, $this->school(fn () => GovMinistrySchoolStatsDaily::query()->where('gov_ministry_school_stats_daily.school_id', $school)->sole()->staff_active_count, $school));
        }
    }

    public function test_expiry_inside_production_chunk_rolls_back_rows_and_checkpoint_together(): void
    {
        $this->world();
        $generation = $this->dispatch('rollback');
        $this->finished($this->console('expire', ['government:daily-stats:work', '--once'], ['expire_on_insert' => true]), 1, 'checkpoint lost its lease');
        $this->assertSame(0, $this->rows());
        $this->assertSame(['building', null], [$generation->refresh()->status, $generation->checkpoint]);
        $this->finished($this->console('retry', ['government:daily-stats:work', '--once']), 0, '1 row(s) committed');
        $this->assertSame(1, $this->rows());
    }

    public function test_production_worker_fails_closed_for_a_legacy_checkpoint_without_snapshot(): void
    {
        $this->world();
        $legacy = GovProjectionGeneration::query()->create(['kind' => 'daily_stats', 'status' => 'building', 'window_from' => '2026-10-10',
            'window_to' => '2026-10-10', 'high_water_mark' => now('UTC'), 'checkpoint' => ['last_school' => $this->schools[0]]]);
        $pending = $this->dispatch('pending');
        $this->finished($this->console('legacy', ['government:daily-stats:work', '--once']), 1, 'original membership requires owner resolution');
        $this->assertSame(['building', null, ['last_school' => $this->schools[0]]], [$legacy->refresh()->status, $legacy->school_ids_snapshot, $legacy->checkpoint]);
        $this->assertSame('pending', $pending->refresh()->status);
        $this->assertStringNotContainsString('directory', (string) file_get_contents($this->barrier.'/legacy.events'));
        $this->assertSame(0, $this->rows());
    }

    public function test_unused_request_migration_rolls_back_and_reapplies_but_pending_and_used_requests_retain_custody(): void
    {
        $this->world();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_16_230000_admit_daily_rebuild_requests.php';
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $migration->down());
        $this->assertFalse(Schema::hasColumn('gov_projection_generations', 'request_key'));
        DB::transaction(fn () => $migration->up());
        OwnerRuntimeFixture::connect();
        $generation = $this->dispatch('custody');
        foreach (['pending', 'complete'] as $state) {
            $this->assertSame($state, $generation->refresh()->status);
            OwnerRuntimeFixture::restore();
            try {
                DB::transaction(fn () => $migration->down());
                $this->fail('Pending/used request custody must survive rollback.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('Retain generation custody', $e->getMessage());
            }
            $this->assertTrue(Schema::hasColumn('gov_projection_generations', 'request_key'));
            OwnerRuntimeFixture::connect();
            $this->assertSame($generation->id, $this->dispatch('custody')->id);
            if ($state === 'pending') {
                $this->finished($this->console('custody-1', ['government:daily-stats:work', '--once']));
                $this->finished($this->console('custody-2', ['government:daily-stats:work', '--once']));
            }
        }
    }

    public function test_admission_rejects_conflicting_key_and_ambient_transaction_without_changing_custody(): void
    {
        $this->world();
        $generation = $this->dispatch('same');
        try {
            $this->dispatch('same', '2026-10-09');
            $this->fail('A duplicate key cannot silently replace its window.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('different window', $e->getMessage());
        }
        try {
            DB::transaction(fn () => $this->dispatch('uncommitted'));
            $this->fail('Admission cannot return success before its owner commit.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('outside a SQL transaction', $e->getMessage());
        }
        $this->assertSame($generation->id, GovProjectionGeneration::query()->sole()->id);
        $this->finished($this->console('bad-date', ['government:daily-stats:dispatch', 'bad', '--from=2026-02-30', '--to=2026-03-01']), 1, 'valid YYYY-MM-DD');
        $this->assertSame(1, GovProjectionGeneration::query()->count());
    }

    private function world(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->barrier = storage_path('framework/testing/daily-console-'.Str::uuid7());
        mkdir($this->barrier, 0o700, true);
        $this->schools = [(string) Str::uuid7(), (string) Str::uuid7()];
        sort($this->schools, SORT_STRING);
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $ministry = Ministry::factory()->create()->id;
        foreach ($this->schools as $school) {
            $this->school(fn () => app(ChangeSchoolJurisdiction::class)->execute(schoolId: $school, newMinistryId: $ministry, actorId: $actor, effectiveFrom: '2026-01-01'), $school);
        }
    }

    private function dispatch(string $key, string $from = '2026-10-10'): GovProjectionGeneration
    {
        return app(DispatchDailyStatsRebuild::class)->dispatch($key, new DateTimeImmutable('2026-10-12 03:00:00 UTC'),
            IncrementalWindow::backfill(new DateTimeImmutable($from), new DateTimeImmutable('2026-10-10')));
    }

    private function console(string $slot, array $arguments, array $options = [], array $env = []): Process
    {
        $fixture = $this->barrier.'/'.$slot.'.json';
        file_put_contents($fixture, json_encode($options + ['slot' => $slot, 'barrier' => $this->barrier, 'schools' => $this->schools], JSON_THROW_ON_ERROR));
        $app = getenv('EDUFY_TEST_APP');
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file='.__DIR__.'/Fixtures/daily-console-bootstrap.php', $app.'/artisan', ...$arguments], $app,
            ['DAILY_CONSOLE_FIXTURE' => $fixture, ...$env], timeout: 30);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }

    private function finished(Process $process, int $exit = 0, ?string $output = null): void
    {
        $actual = $process->wait();
        $this->assertSame($exit, $actual, $process->getOutput().$process->getErrorOutput());
        if ($output !== null) {
            $this->assertStringContainsString($output, $process->getOutput().$process->getErrorOutput());
        }
        $fixture = json_decode((string) file_get_contents($process->getEnv()['DAILY_CONSOLE_FIXTURE']), true, flags: JSON_THROW_ON_ERROR);
        $events = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($fixture['barrier'].'/'.$fixture['slot'].'.events', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            $this->assertSame('government_runtime', $event['login']);
            $this->assertSame(0, $event['transaction_level']);
        }
        fwrite(STDOUT, 'Daily stats production artisan '.json_encode(['command' => $process->getCommandLine(), 'exit' => $actual,
            'output' => trim($process->getOutput()), 'events' => $events], JSON_THROW_ON_ERROR)."\n");
    }

    private function paused(string $slot, Process $process): void
    {
        $this->await(fn (): bool => is_file($this->barrier.'/'.$slot.'.paused'), $process);
        $events = (string) file_get_contents($this->barrier.'/'.$slot.'.events');
        $this->assertStringContainsString('government_runtime', $events);
        $this->assertStringNotContainsString('"transaction_level":1', $events);
    }

    private function await(\Closure $condition, Process ...$processes): void
    {
        $until = microtime(true) + 20;
        while (! $condition()) {
            $output = '';
            $running = false;
            foreach ($processes as $process) {
                $running = $process->isRunning() || $running;
                $output .= $process->getOutput().$process->getErrorOutput();
            }
            if (! $running || microtime(true) > $until) {
                $this->fail('Production console barrier failed: '.$output);
            }
            usleep(10_000);
        }
    }

    private function expire(): void
    {
        GovProjectionGeneration::query()->where('status', 'building')->update(['lease_expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
    }

    private function unlocked(): void
    {
        DB::transaction(function (): void {
            $this->assertNotEmpty(GovProjectionGeneration::query()->lock('FOR UPDATE NOWAIT')->get());
        });
    }

    private function rows(): int
    {
        return array_sum(array_map(fn (string $school): int => $this->school(fn () => GovMinistrySchoolStatsDaily::query()->where('gov_ministry_school_stats_daily.school_id', $school)->count(), $school), $this->schools));
    }

    private function school(\Closure $operation, string $school): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), $operation);
    }
}
