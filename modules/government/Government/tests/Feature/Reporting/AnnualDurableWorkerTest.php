<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;
use Government\Domain\Reporting\Jobs\DispatchAnnualContingentSnapshot;
use Government\Infrastructure\Tenancy\AnnualJurisdictionSqlExemption;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

final class AnnualDurableWorkerTest extends ServiceTestCase
{
    /** The killed worker holds a short lease (env override) so natural expiry is exercised in seconds, not 60s. */
    private const int KILL_LEASE_SECONDS = 2;

    private array $processes = [];

    private array $schools = [];

    private string $barrier;

    private string $ministry;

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

    public function test_production_admission_is_durable_idempotent_and_keeps_distinct_pending_requests(): void
    {
        $this->world();
        $this->finished($this->console('admit', ['government:annual-contingent:dispatch', 'first', '2026-06-30']));
        $a = GovProjectionGeneration::query()->sole();
        $this->assertSame(['pending', 0, null, null], [$a->status, $a->attempts, $a->school_ids_snapshot, $a->checkpoint]);
        $b = $this->dispatch('second', '2026-07-31');
        $this->finished($this->console('duplicate', ['government:annual-contingent:dispatch', 'first', '2026-06-30']), 0, $a->id);
        $this->assertSame(0, $this->rows());
        $this->finished($this->console('one', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $this->assertSame(['building', ['last_school' => $this->schools[0]]], [$a->refresh()->status, $a->checkpoint]);
        $this->assertSame('pending', $b->refresh()->status);
        $this->finished($this->console('two', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $this->assertSame('complete', $a->refresh()->status);
        $this->assertSame($a->id, $this->dispatch('first')->id);
        $this->finished($this->console('three', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $this->finished($this->console('four', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $this->assertSame('complete', $b->refresh()->status);
        $this->finished($this->console('idle', ['government:annual-contingent:work', '--once']), 0, 'idle');
        $this->assertSame(2, GovProjectionGeneration::query()->count());
        $this->assertSame(4, $this->rows());
    }

    public function test_annual_and_daily_admission_with_the_same_key_and_date_remain_distinct(): void
    {
        $this->world();
        $annual = $this->dispatch('shared');
        $this->assertNull($annual->request_key);
        $this->assertSame('shared', $annual->annual_request_key);
        $this->finished($this->console('daily', ['government:daily-stats:dispatch', 'shared', '--from=2026-06-30', '--to=2026-06-30']));
        $daily = GovProjectionGeneration::query()->where('kind', 'daily_stats')->sole();
        $this->assertNotSame($annual->id, $daily->id);
        $this->assertSame('shared', $daily->request_key);
        $this->assertNull($daily->annual_request_key);
        $this->assertSame($annual->id, $this->dispatch('shared')->id);
        $this->finished($this->console('daily-retry', ['government:daily-stats:dispatch', 'shared', '--from=2026-06-30', '--to=2026-06-30']), 0, $daily->id);
        $this->finished($this->console('annual-worker', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $this->assertSame(['pending', 0], [$daily->refresh()->status, $daily->attempts]);
        $this->assertSame('building', $annual->refresh()->status);
        $this->assertSame(2, GovProjectionGeneration::query()->count());
    }

    public function test_concurrent_production_dispatchers_deduplicate_and_do_not_drop_distinct_intents(): void
    {
        $this->world();
        $workers = [];
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:annual_contingent:claim']);
        try {
            foreach (['a' => 'same', 'b' => 'same', 'c' => 'different'] as $slot => $key) {
                $workers[$slot] = $this->console($slot, ['government:annual-contingent:dispatch', $key, '2026-06-30']);
            }
            foreach ($workers as $slot => $process) {
                $this->waiting($slot, $process);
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

    public function test_concurrent_production_workers_have_one_live_claim_and_keep_busy_admission(): void
    {
        $this->world();
        $a = $this->dispatch('first');
        $b = $this->dispatch('second');
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:annual_contingent:claim']);
        try {
            $one = $this->console('one', ['government:annual-contingent:work', '--once'], ['pause' => 'membership']);
            $two = $this->console('two', ['government:annual-contingent:work', '--once'], ['pause' => 'membership']);
            $this->waiting('one', $one);
            $this->waiting('two', $two);
        } finally {
            DB::commit();
        }
        $this->await(fn (): bool => is_file($this->barrier.'/one.paused') || is_file($this->barrier.'/two.paused'), $one, $two);
        $winner = is_file($this->barrier.'/one.paused') ? 'one' : 'two';
        $this->finished($winner === 'one' ? $two : $one, 0, 'idle');
        $this->assertSame(['building', 1], [$a->refresh()->status, $a->attempts]);
        $this->assertSame(['pending', 0], [$b->refresh()->status, $b->attempts]);
        $this->unlocked();
        $this->finished($this->console('busy-admit', ['government:annual-contingent:dispatch', 'third', '2026-06-30']));
        $this->assertSame(2, GovProjectionGeneration::query()->where('status', 'pending')->count());
        touch($this->barrier.'/'.$winner.'.release');
        $this->finished($winner === 'one' ? $one : $two, 0, '1 school(s) committed');
    }

    public function test_sigkill_of_admitting_process_retains_committed_pending_intent(): void
    {
        $this->world();
        $old = $this->console('admitted', ['government:annual-contingent:dispatch', 'kill', '2026-06-30'], ['pause' => 'admitted']);
        $this->paused('admitted', $old);
        $a = GovProjectionGeneration::query()->sole();
        $this->assertSame('pending', $a->status);
        $old->signal(9);
        $old->wait();
        $this->assertSame(9, $old->getTermSignal());
        fwrite(STDOUT, "Annual contingent dispatcher SIGKILL signal=9; pending intent retained.\n");
        $this->finished($this->console('retry', ['government:annual-contingent:dispatch', 'kill', '2026-06-30']), 0, $a->id);
        $this->finished($this->console('work', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $this->assertSame(1, GovProjectionGeneration::query()->count());
    }

    public function test_sigkill_after_atomic_school_checkpoint_and_natural_lease_restart_keeps_membership(): void
    {
        $this->world();
        $a = $this->dispatch('kill');
        $old = $this->console('killed', ['government:annual-contingent:work'], ['pause' => 'checkpoint'], ['GOVERNMENT_REPORTING_LEASE_SECONDS' => (string) self::KILL_LEASE_SECONDS]);
        $this->paused('killed', $old);
        $this->assertSame(['last_school' => $this->schools[0]], $a->refresh()->checkpoint);
        $this->assertSame($this->schools, $a->school_ids_snapshot);
        $this->assertSame(array_fill_keys($this->schools, $this->ministry), $a->annual_jurisdictions_snapshot);
        $this->assertSame(1, $this->rows());
        $this->unlocked();
        $old->signal(9);
        $old->wait();
        $this->assertSame(9, $old->getTermSignal());
        $newSchool = (string) Str::uuid7();
        $this->addSchool($newSchool);
        $this->finished($this->console('busy', ['government:annual-contingent:work', '--once']), 0, 'idle');
        $token = $a->lease_token;
        $until = microtime(true) + self::KILL_LEASE_SECONDS + 5;
        while (! DB::selectOne('SELECT lease_expires_at <= clock_timestamp() AS expired FROM gov_projection_generations WHERE id = ?', [$a->id])->expired) {
            if (microtime(true) > $until) {
                $this->fail('Annual production lease did not expire in 65 seconds.');
            }
            usleep(100_000);
        }
        fwrite(STDOUT, "Annual contingent worker SIGKILL signal=9; real (short, env) lease expired naturally.\n");
        $this->finished($this->console('restart', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $this->assertSame(['complete', 2, ['last_school' => $this->schools[1]]], [$a->refresh()->status, $a->attempts, $a->checkpoint]);
        $this->assertSame($this->schools, $a->school_ids_snapshot);
        $this->assertNotSame($token, $a->lease_token);
        $this->assertSame(2, $this->rows());
        $this->assertSame(0, $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $newSchool)->count(), $newSchool));
        $events = (string) file_get_contents($this->barrier.'/restart.events');
        $this->assertStringNotContainsString('facts:'.$this->schools[0], $events);
    }

    public function test_stale_membership_snapshot_write_is_denied_after_takeover(): void
    {
        $this->world();
        $a = $this->dispatch('membership');
        $old = $this->console('old', ['government:annual-contingent:work', '--once'], ['pause' => 'membership']);
        $this->paused('old', $old);
        $this->unlocked();
        $this->expire();
        $newSchool = (string) Str::uuid7();
        $this->addSchool($newSchool);
        $this->finished($this->console('next', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $before = $a->refresh()->getAttributes();
        touch($this->barrier.'/old.release');
        $this->finished($old, 1, 'live building lease');
        $this->assertSame($before, $a->refresh()->getAttributes());
        $this->assertContains($newSchool, $a->school_ids_snapshot);
        $this->assertSame(1, $this->rows());
    }

    public function test_takeover_after_membership_commit_cannot_lend_the_successor_token_to_the_old_worker(): void
    {
        $this->world();
        $a = $this->dispatch('captured');
        $old = $this->console('old', ['government:annual-contingent:work', '--once'], ['pause' => 'membership-committed']);
        $this->paused('old', $old);
        $oldToken = $a->refresh()->lease_token;
        $this->assertSame($this->schools, $a->school_ids_snapshot);
        $this->expire();
        $next = $this->console('next', ['government:annual-contingent:work', '--once'], ['pause' => 'facts:'.$this->schools[0]]);
        $this->paused('next', $next);
        $this->assertNotSame($oldToken, $a->refresh()->lease_token);
        $before = $a->getAttributes();
        touch($this->barrier.'/old.release');
        $this->finished($old, 1, 'checkpoint lost its lease');
        $this->assertSame($before, $a->refresh()->getAttributes());
        $this->assertSame(0, $this->rows());
        touch($this->barrier.'/next.release');
        $this->finished($next, 0, '1 school(s) committed');
    }

    public function test_stale_source_cannot_write_snapshot_checkpoint_or_error_after_takeover_and_completion(): void
    {
        $this->world();
        $a = $this->dispatch('stale');
        $old = $this->console('old', ['government:annual-contingent:work', '--once'], ['pause' => 'facts:'.$this->schools[0]]);
        $this->paused('old', $old);
        $this->unlocked();
        $this->expire();
        $next = $this->console('next', ['government:annual-contingent:work', '--once'], ['pause' => 'facts:'.$this->schools[0], 'students' => 19]);
        $this->paused('next', $next);
        $before = $a->refresh()->getAttributes();
        touch($this->barrier.'/old.release');
        $this->finished($old, 1, 'live building lease');
        $this->assertSame($before, $a->refresh()->getAttributes());
        $this->assertSame(0, $this->rows());
        touch($this->barrier.'/next.release');
        $this->finished($next, 0, '1 school(s) committed');
        $staleError = $this->console('stale-error', ['government:annual-contingent:work', '--once'], ['pause' => 'facts:'.$this->schools[1], 'fail' => true]);
        $this->paused('stale-error', $staleError);
        $this->expire();
        $this->finished($this->console('finish', ['government:annual-contingent:work', '--once'], ['students' => 19]), 0, '1 school(s) committed');
        $before = $a->refresh()->getAttributes();
        touch($this->barrier.'/stale-error.release');
        $this->finished($staleError, 1, 'Fixture annual source unavailable');
        $this->assertSame($before, $a->refresh()->getAttributes());
        $this->assertSame('complete', $a->status);
        foreach ($this->schools as $school) {
            $this->assertSame(19, $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $school)->sole()->students_total, $school));
        }
    }

    public function test_stale_finalize_cannot_change_a_completed_empty_local_scope(): void
    {
        $this->world(false);
        $a = $this->dispatch('empty');
        $old = $this->console('old', ['government:annual-contingent:work', '--once'], ['pause' => 'finalize']);
        $this->paused('old', $old);
        $this->unlocked();
        $this->expire();
        $this->finished($this->console('finish', ['government:annual-contingent:work', '--once']), 0, '0 school(s) committed');
        $before = $a->refresh()->getAttributes();
        touch($this->barrier.'/old.release');
        $this->finished($old, 1, 'live building lease');
        $this->assertSame($before, $a->refresh()->getAttributes());
        $this->assertSame(['complete', [], []], [$a->status, $a->school_ids_snapshot, $a->annual_jurisdictions_snapshot]);
    }

    public function test_expiry_during_snapshot_insert_rolls_back_snapshot_and_checkpoint_together(): void
    {
        $this->world();
        $a = $this->dispatch('rollback');
        $this->finished($this->console('expire', ['government:annual-contingent:work', '--once'], ['expire_on_insert' => true]), 1, 'checkpoint lost its lease');
        $this->assertSame(0, $this->rows());
        $this->assertNull($a->refresh()->checkpoint);
        $this->assertSame('building', $a->status);
        $this->finished($this->console('retry', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
        $this->assertSame(1, $this->rows());
    }

    public function test_partial_unknown_missing_and_unavailable_sources_do_not_create_official_rows_or_checkpoints(): void
    {
        $this->world();
        $a = $this->dispatch('source');
        foreach ([['report_completeness' => 'partial'], ['contingent_completeness' => 'missing'], ['report_completeness' => 'unknown'],
            ['missing_year' => true], ['pause' => 'contingent', 'fail' => true]] as $i => $options) {
            $process = $this->console('bad-'.$i, ['government:annual-contingent:work', '--once'], $options);
            if (isset($options['pause'])) {
                $this->paused('bad-'.$i, $process);
                $this->unlocked();
                touch($this->barrier.'/bad-'.$i.'.release');
            }
            $this->finished($process, 1);
            $this->assertSame(['building', null, null], [$a->refresh()->status, $a->checkpoint, $a->lease_expires_at]);
            $this->assertNotNull($a->last_error);
            $this->assertSame(0, $this->rows());
        }
        $this->finished($this->console('recover', ['government:annual-contingent:work', '--once']), 0, '1 school(s) committed');
    }

    public function test_first_official_row_is_immutable_on_resume_and_new_intent_and_incomplete_existing_row_blocks(): void
    {
        $this->world();
        $a = $this->dispatch('first');
        $this->finished($this->console('first-1', ['government:annual-contingent:work', '--once']));
        $this->finished($this->console('first-2', ['government:annual-contingent:work', '--once']));
        $original = array_map(fn (string $school): array => $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $school)->sole()->getAttributes(), $school), $this->schools);
        $b = $this->dispatch('again');
        $this->finished($this->console('again-1', ['government:annual-contingent:work', '--once'], ['students' => 99, 'missing_year' => true]));
        $this->finished($this->console('again-2', ['government:annual-contingent:work', '--once'], ['students' => 99, 'missing_year' => true]));
        $this->assertSame('complete', $b->refresh()->status);
        foreach ($this->schools as $i => $school) {
            $this->assertSame($original[$i], $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $school)->sole()->getAttributes(), $school));
        }
        $this->assertStringNotContainsString('facts:', (string) file_get_contents($this->barrier.'/again-1.events'));
        $date = '2026-07-31';
        $row = $this->school(fn () => GovSchoolContingentSnapshot::factory()->create(['school_id' => $this->schools[0], 'ministry_id' => $this->ministry,
            'snapshot_date' => $date, 'completeness' => null]), $this->schools[0]);
        $c = $this->dispatch('legacy', $date);
        $row = $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->whereKey($row->id)->sole(), $this->schools[0]);
        $before = $row->getAttributes();
        $this->finished($this->console('legacy', ['government:annual-contingent:work', '--once']), 1, 'Existing official snapshots are immutable');
        $this->assertNull($c->refresh()->checkpoint);
        $this->assertSame($before, $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->whereKey($row->id)->sole()->getAttributes(), $this->schools[0]));
        $this->assertSame('complete', $a->refresh()->status);
    }

    public function test_captured_school_cannot_be_silently_skipped_when_dated_jurisdiction_disappears(): void
    {
        $this->world();
        $a = $this->dispatch('jurisdiction');
        $this->finished($this->console('one', ['government:annual-contingent:work', '--once']));
        $school = $this->schools[1];
        $this->school(fn () => SchoolMinistryHistory::query()->where('school_id', $school)->update(['valid_to' => '2026-06-01']), $school);
        $this->finished($this->console('missing', ['government:annual-contingent:work', '--once']), 1, 'outside the school jurisdiction');
        $this->assertSame(['building', ['last_school' => $this->schools[0]]], [$a->refresh()->status, $a->checkpoint]);
        $this->assertSame($this->schools, $a->school_ids_snapshot);
        $this->assertSame(1, $this->rows());
    }

    public function test_unused_migration_rolls_back_but_pending_and_used_annual_custody_and_membership_are_protected(): void
    {
        $this->world();
        $function = DB::selectOne("SELECT n.nspname AS schema, pg_get_userbyid(p.proowner) AS owner FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'government' AND p.proname = 'gov_annual_preserve_generation'");
        $this->assertSame(['government', 'government_owner'], [$function->schema, $function->owner]);
        $trigger = DB::selectOne("SELECT c.relname AS parent FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'government' AND t.tgname = 'gov_annual_generation_immutable'");
        $this->assertSame('gov_projection_generations', $trigger->parent);
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_010000_preserve_annual_generation_custody.php';
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $migration->down());
        $this->assertFalse(Schema::hasColumn('gov_projection_generations', 'annual_jurisdictions_snapshot'));
        $this->assertFalse(Schema::hasColumn('gov_projection_generations', 'annual_request_key'));
        DB::transaction(fn () => $migration->up());
        OwnerRuntimeFixture::connect();
        $a = $this->dispatch('custody');
        foreach (['pending', 'complete'] as $state) {
            $this->assertSame($state, $a->refresh()->status);
            OwnerRuntimeFixture::restore();
            try {
                DB::transaction(fn () => $migration->down());
                $this->fail('Annual intent custody must survive rollback.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('Retain generation custody', $e->getMessage());
            }
            $this->assertTrue(Schema::hasColumn('gov_projection_generations', 'annual_jurisdictions_snapshot'));
            $this->assertTrue(Schema::hasColumn('gov_projection_generations', 'annual_request_key'));
            OwnerRuntimeFixture::connect();
            if ($state === 'pending') {
                $this->finished($this->console('one', ['government:annual-contingent:work', '--once']));
                $this->deny(fn () => $a->refresh()->update(['school_ids_snapshot' => []]), 'membership is immutable');
                $this->finished($this->console('two', ['government:annual-contingent:work', '--once']));
            }
        }
        $this->deny(fn () => $a->update(['checkpoint' => null]), 'Complete annual generation is immutable');
        $this->deny(fn () => $a->delete(), 'custody cannot be deleted');
    }

    public function test_invalid_admission_and_legacy_checkpoint_fail_closed(): void
    {
        $this->world();
        $a = $this->dispatch('same');
        $this->finished($this->console('conflict', ['government:annual-contingent:dispatch', 'same', '2026-07-31']), 1, 'different intent');
        $this->finished($this->console('bad-date', ['government:annual-contingent:dispatch', 'invalid', '2026-02-30']), 1, 'YYYY-MM-DD');
        try {
            DB::transaction(fn () => $this->dispatch('uncommitted'));
            $this->fail('Admission must commit its own intent.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('outside a SQL transaction', $e->getMessage());
        }
        $a->update(['status' => 'building', 'checkpoint' => ['last_school' => $this->schools[0]]]);
        $this->finished($this->console('legacy', ['government:annual-contingent:work', '--once']), 1, 'original membership requires owner resolution');
        $this->assertSame(0, $this->rows());
        $this->assertNull($a->refresh()->school_ids_snapshot);
        $this->assertSame(1, GovProjectionGeneration::query()->count());
    }

    public function test_continuous_production_worker_drains_committed_intents_without_live_dispatchers(): void
    {
        $this->world();
        $a = $this->dispatch('continuous-a');
        $b = $this->dispatch('continuous-b');
        $worker = $this->console('continuous', ['government:annual-contingent:work']);
        $this->await(fn (): bool => $b->refresh()->status === 'complete' && substr_count($worker->getOutput(), '1 school(s) committed') === 4, $worker);
        $this->assertSame('complete', $a->refresh()->status);
        $this->assertSame(2, $this->rows(), 'A distinct intent must reuse the immutable official school/date rows.');
        $this->assertTrue($worker->isRunning());
        $worker->signal(9);
        $worker->wait();
        $this->assertSame(9, $worker->getTermSignal());
        fwrite(STDOUT, "Annual contingent continuous worker drained two intents in four bounded steps; stopped with signal=9.\n");
    }

    public function test_membership_read_exemption_cannot_grant_other_tables_frames_or_writes(): void
    {
        $this->world();
        $exemption = new AnnualJurisdictionSqlExemption;
        $frame = ['class' => BuildAnnualContingentSnapshotJob::class, 'function' => 'schoolSnapshot'];
        $this->assertTrue($exemption->bypassesSelect('org_school_ministry_history', [$frame]));
        $this->assertFalse($exemption->bypassesSelect('gov_school_contingent_snapshots', [$frame]));
        $this->assertFalse($exemption->bypassesSelect('org_school_ministry_history', [['class' => $frame['class'], 'function' => 'workNext']]));
        $this->assertFalse($exemption->bypassesSelect('org_school_ministry_history', [['class' => self::class, 'function' => 'schoolSnapshot']]));
        $this->assertFalse($exemption->bypassesSchoolCarrier('update org_school_ministry_history set valid_to = ?', ['2026-06-30'], 'org_school_ministry_history', [$frame], DB::connection()));
        try {
            app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DB::table('org_school_ministry_history')->get());
            $this->fail('Ordinary owner code cannot read cross-school history through the annual exemption.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Raw-', $e->getMessage());
        }
    }

    private function world(bool $jurisdiction = true): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->barrier = storage_path('framework/testing/annual-console-'.Str::uuid7());
        mkdir($this->barrier, 0o700, true);
        $this->schools = [(string) Str::uuid7(), (string) Str::uuid7()];
        sort($this->schools, SORT_STRING);
        $this->ministry = Ministry::factory()->create()->id;
        if ($jurisdiction) {
            foreach ($this->schools as $school) {
                $this->addSchool($school);
            }
        }
    }

    private function addSchool(string $school): void
    {
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->school(fn () => app(ChangeSchoolJurisdiction::class)->execute(schoolId: $school, newMinistryId: $this->ministry, actorId: $actor, effectiveFrom: '2026-01-01'), $school);
    }

    private function dispatch(string $key, string $date = '2026-06-30'): GovProjectionGeneration
    {
        return app(DispatchAnnualContingentSnapshot::class)->dispatch($key, $date);
    }

    private function waiting(string $slot, Process $process): void
    {
        $this->await(function () use ($slot): bool {
            DB::select('SELECT pg_stat_clear_snapshot()');

            return (bool) DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock') AS waiting", ['edufy-annual-'.$slot])->waiting;
        }, $process);
    }

    private function deny(\Closure $operation, string $message): void
    {
        try {
            DB::transaction($operation);
            $this->fail('Annual SQL custody was mutable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function console(string $slot, array $arguments, array $options = [], array $env = []): Process
    {
        $fixture = $this->barrier.'/'.$slot.'.json';
        file_put_contents($fixture, json_encode($options + ['slot' => $slot, 'barrier' => $this->barrier, 'schools' => $this->schools], JSON_THROW_ON_ERROR));
        $app = getenv('EDUFY_TEST_APP');
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file='.__DIR__.'/Fixtures/annual-console-bootstrap.php', $app.'/artisan', ...$arguments], $app,
            ['ANNUAL_CONSOLE_FIXTURE' => $fixture, ...$env], timeout: 180);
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
        $fixture = json_decode((string) file_get_contents($process->getEnv()['ANNUAL_CONSOLE_FIXTURE']), true, flags: JSON_THROW_ON_ERROR);
        $events = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($fixture['barrier'].'/'.$fixture['slot'].'.events', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            $this->assertSame('government_runtime', $event['login']);
            $this->assertSame(0, $event['transaction_level']);
        }
        fwrite(STDOUT, 'Annual contingent production artisan '.json_encode(['command' => $process->getCommandLine(), 'exit' => $actual,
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
        // G-DET: wait on the barrier event itself, not on a wall-clock deadline (a cold artisan boot on a loaded runner took
        // longer than the old 20 s). Fail only on a real cause: every process exited without reaching the barrier, or a
        // process exceeded its own hang guard (Process timeout → ProcessTimedOutException).
        while (! $condition()) {
            $running = false;
            foreach ($processes as $process) {
                $process->checkTimeout();
                $running = $process->isRunning() || $running;
            }
            if (! $running) {
                if ($condition()) {
                    return;
                }
                $output = '';
                foreach ($processes as $process) {
                    $output .= '[exit '.$process->getExitCode().'] '.$process->getOutput().$process->getErrorOutput();
                }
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
        return array_sum(array_map(fn (string $school): int => $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $school)->count(), $school), $this->schools));
    }

    private function school(\Closure $operation, string $school): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), $operation);
    }
}
