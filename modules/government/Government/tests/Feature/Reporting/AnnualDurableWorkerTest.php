<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovAnnualMember;
use Government\Domain\Models\GovAnnualStaging;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;
use Government\Domain\Reporting\Jobs\DispatchAnnualContingentSnapshot;
use Government\Infrastructure\Tenancy\AnnualJurisdictionSqlExemption;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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

    public function test_admission_is_durable_namespaced_idempotent_and_conflicting_input_fails(): void
    {
        $this->world();
        $this->finished($this->console('admit', ['government:annual-contingent:dispatch', 'first', '2026-06-30']));
        $a = $this->dispatch('first');
        $this->assertSame(['pending', 0, null], [$a->status, $a->attempts, $a->checkpoint]);
        $this->finished($this->console('duplicate', ['government:annual-contingent:dispatch', 'first', '2026-06-30']), 0, $a->id);
        $this->finished($this->console('conflict', ['government:annual-contingent:dispatch', 'first', '2026-07-31']), 1, 'different intent');
        $this->finished($this->console('date', ['government:annual-contingent:dispatch', 'bad', '2026-02-30']), 1, 'YYYY-MM-DD');
        $this->finished($this->console('daily', ['government:daily-stats:dispatch', 'first', '--from=2026-06-30', '--to=2026-06-30']));
        $this->assertSame(2, GovProjectionGeneration::query()->count());
        $this->assertSame(0, $this->rows());
    }

    public function test_private_staging_full_reconcile_bounded_official_inserts_and_atomic_head(): void
    {
        $this->world();
        $a = $this->dispatch('whole');
        $this->step('manifest');
        $this->assertNull($this->annualHead());
        $this->step('stage-one');
        $this->assertSame(1, $this->stageCount());
        $this->assertSame(0, $this->rows());
        $this->assertNull($this->annualHead());
        $this->step('stage-two');
        $this->assertSame(0, $this->rows());
        $this->step('reconcile');
        $this->assertSame('official', DB::table('gov_annual_runs')->value('phase'));
        $this->assertNotNull(DB::table('gov_annual_runs')->value('receipt'));
        $this->step('official-one');
        $this->assertSame(1, $this->rows());
        $this->assertNull($this->annualHead(), 'An isolated official row is custody, not a report.');
        $this->step('official-two');
        $this->assertSame('building', $a->refresh()->status);
        $this->assertNull($this->annualHead());
        $this->step('publish');
        $this->assertSame([$a->id, 'complete', 2], [$this->annualHead(), $a->refresh()->status, $this->memberCount()]);
        $this->step('release');
        $this->assertTrue(DB::table('gov_annual_runs')->value('released'));
    }

    public function test_unknown_manifest_and_partial_bundle_never_publish_or_insert_official_rows(): void
    {
        $this->world();
        $this->dispatch('unknown');
        foreach (['coverage', 'roster', 'authority_reconciliation'] as $key) {
            $this->finished($this->console('unknown-'.$key, ['government:annual-contingent:work', '--once'], ['manifest_overrides' => [$key => 'unknown']]), 1, 'unavailable');
            $this->assertSame(0, $this->stageCount());
        }
        $this->step('manifest');
        $this->finished($this->console('partial', ['government:annual-contingent:work', '--once'], ['report_completeness' => 'partial']), 1, 'coverage');
        $this->assertSame(0, $this->rows());
        $this->assertNull($this->annualHead());
    }

    public function test_default_real_source_is_unavailable_even_for_empty_local_membership(): void
    {
        $this->world(false);
        $g = $this->dispatch('empty');
        try {
            app(BuildAnnualContingentSnapshotJob::class)->workNext();
            $this->fail('Local empty history is not source completeness.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('M4/M5/M6/M8', $e->getMessage());
        }
        $this->assertSame('building', $g->refresh()->status);
        $this->assertNull($this->annualHead());
        $this->assertSame(0, $this->rows());
    }

    public function test_synthetic_witnessed_empty_can_publish_but_does_not_qualify_real_source(): void
    {
        $this->world(false);
        $g = $this->dispatch('synthetic-empty');
        $this->drain('empty', $g);
        $this->assertSame($g->id, $this->annualHead());
        $this->assertSame(0, $this->memberCount());
        $manifest = json_decode(DB::table('gov_annual_runs')->value('manifest'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($manifest['synthetic']);
    }

    public function test_complete_reconciliation_rejects_changed_content_or_missing_staged_school(): void
    {
        $this->world();
        $g = $this->dispatch('root');
        $this->step('manifest');
        $this->finished($this->console('wrong', ['government:annual-contingent:work', '--once'], ['students' => 99]));
        $this->step('stage-other');
        $this->finished($this->console('mismatch', ['government:annual-contingent:work', '--once']), 1, 'reconciliation');
        $this->assertSame(0, $this->rows());
        $this->assertNull($this->annualHead());
        $this->assertSame('building', $g->refresh()->status);
    }

    public function test_identical_official_rows_keep_first_values_and_submission_but_conflicting_rows_block(): void
    {
        $this->world();
        $a = $this->dispatch('first');
        $this->drain('first', $a);
        $original = $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->sole()->getAttributes(), $this->schools[0]);
        $b = $this->dispatch('identical');
        $this->drain('identical', $b);
        $this->assertSame(2, $this->rows());
        $this->assertSame($original, $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->sole()->getAttributes(), $this->schools[0]));
        $c = $this->dispatch('conflict');
        for ($i = 0; $i < 4; $i++) {
            $this->step('changed-'.$i, ['students' => 99]);
        }
        $this->finished($this->console('official-conflict', ['government:annual-contingent:work', '--once'], ['students' => 99]), 1, 'official_basis_conflict');
        $this->assertSame($b->id, $this->annualHead());
        $this->assertSame('building', $c->refresh()->status);
        $this->assertSame($original, $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->sole()->getAttributes(), $this->schools[0]));
    }

    public function test_legacy_unknown_official_proof_is_preserved_and_blocks_reuse(): void
    {
        $this->world();
        $row = $this->school(fn () => GovSchoolContingentSnapshot::factory()->create(['school_id' => $this->schools[0], 'ministry_id' => $this->ministry, 'snapshot_date' => '2026-06-30', 'completeness' => null]), $this->schools[0]);
        $before = $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->whereKey($row->id)->sole()->getAttributes(), $this->schools[0]);
        $this->dispatch('legacy');
        for ($i = 0; $i < 4; $i++) {
            $this->step('legacy-'.$i);
        }
        $this->finished($this->console('legacy-conflict', ['government:annual-contingent:work', '--once']), 1, 'official_basis_conflict');
        $this->assertSame($before, $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->whereKey($row->id)->sole()->getAttributes(), $this->schools[0]));
        $this->assertNull($this->annualHead());
    }

    public function test_source_revocation_and_stale_authority_fence_leave_no_head(): void
    {
        $this->world();
        $g = $this->dispatch('fence');
        $this->step('manifest');
        $worker = $this->console('source', ['government:annual-contingent:work', '--once'], ['pause' => 'status', 'fail' => true]);
        $this->paused('source', $worker);
        $this->unlocked();
        touch($this->barrier.'/source.release');
        $this->finished($worker, 1, 'unavailable');
        $this->school(fn () => SchoolMinistryHistory::query()->where('school_id', $this->schools[0])->update(['valid_to' => '2026-06-01']), $this->schools[0]);
        $this->finished($this->console('stale', ['government:annual-contingent:work', '--once']), 1, 'cut is stale');
        $this->assertSame(0, $this->stageCount());
        $this->assertNull($this->annualHead());
        $this->assertSame('building', $g->refresh()->status);
    }

    public function test_kill_lost_reconcile_reply_and_restart_keep_same_session_and_staging(): void
    {
        $this->world();
        $g = $this->dispatch('crash');
        $this->step('manifest');
        $this->step('stage-one');
        $this->step('stage-two');
        $worker = $this->console('lost', ['government:annual-contingent:work', '--once'], ['pause' => 'reconcile'], ['GOVERNMENT_REPORTING_LEASE_SECONDS' => '2']);
        $this->paused('lost', $worker);
        $manifest = DB::table('gov_annual_runs')->value('manifest');
        $worker->signal(9);
        $worker->wait();
        $this->assertSame(9, $worker->getTermSignal());
        $this->assertNull($this->annualHead());
        $this->waitForLeaseExpiry();
        $this->drain('resume', $g);
        $this->assertSame($manifest, DB::table('gov_annual_runs')->value('manifest'));
        $this->assertSame(2, $this->rows());
        $this->assertSame(2, $this->stageCount());
    }

    public function test_kill_after_first_official_commit_resumes_custody_then_retries_lost_release(): void
    {
        $this->world();
        $g = $this->dispatch('official-crash');
        foreach (['manifest', 'first', 'second', 'reconcile'] as $phase) {
            $this->step($phase);
        }
        $worker = $this->console('committed', ['government:annual-contingent:work', '--once'], ['pause' => 'official-checkpoint'], ['GOVERNMENT_REPORTING_LEASE_SECONDS' => '2']);
        $this->paused('committed', $worker);
        $before = $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->sole()->getAttributes(), $this->schools[0]);
        $worker->signal(9);
        $worker->wait();
        $this->assertSame(1, $this->rows());
        $this->assertNull($this->annualHead());
        $this->waitForLeaseExpiry();
        $this->drain('official-resume', $g);
        $this->assertSame($before, $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->sole()->getAttributes(), $this->schools[0]));
        $release = $this->console('release-lost', ['government:annual-contingent:work', '--once'], ['pause' => 'release', 'fail' => true]);
        $this->paused('release-lost', $release);
        touch($this->barrier.'/release-lost.release');
        $this->finished($release, 1, 'unavailable');
        $this->assertSame($g->id, $this->annualHead());
        $this->assertFalse(DB::table('gov_annual_runs')->value('released'));
        $this->step('release-retry');
        $this->step('duplicate-release');
        $this->assertTrue(DB::table('gov_annual_runs')->value('released'));
        $this->assertSame(2, $this->rows());
    }

    public function test_stale_worker_cannot_write_after_takeover_and_official_insert_rolls_back_on_expiry(): void
    {
        $this->world();
        $g = $this->dispatch('lease');
        $this->step('manifest');
        $old = $this->console('old', ['government:annual-contingent:work', '--once'], ['pause' => 'snapshot:'.$this->schools[0]]);
        $this->paused('old', $old);
        $this->expire();
        $this->step('successor');
        touch($this->barrier.'/old.release');
        $this->finished($old, 1, 'lease');
        $this->assertSame(1, $this->stageCount());
        $this->step('second');
        $this->step('reconcile');
        $this->finished($this->console('expired', ['government:annual-contingent:work', '--once'], ['expire_on_insert' => true]), 1, 'lease');
        $this->assertSame(0, $this->rows());
        $this->assertSame(0, $this->memberCount());
        $this->drain('recover', $g);
        $this->assertSame($g->id, $this->annualHead());
    }

    public function test_sql_custody_rejects_unreconciled_head_and_official_amendment_and_used_downgrade(): void
    {
        $this->world();
        $g = $this->dispatch('custody');
        $this->step('manifest');
        $this->deny(fn () => DB::table('gov_annual_publications')->update(['generation_id' => $g->id]), 'complete reconciled manifest');
        $this->deny(fn () => DB::table('gov_annual_runs')->delete(), 'custody');
        $this->drain('custody', $g);
        $this->deny(fn () => $this->school(fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schools[0])->update(['students_total' => 99]), $this->schools[0]), 'immutable');
        $this->deny(fn () => $this->school(fn () => GovAnnualStaging::query()->where('gov_annual_staging.school_id', $this->schools[0])->update(['basis_digest' => 'sha256:'.str_repeat('0', 64)]), $this->schools[0]), 'lease');
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_07_100000_publish_annual_report_heads.php';
        try {
            DB::transaction(fn () => $migration->down());
            $this->fail('Used custody downgrade');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('custody', $e->getMessage());
        }
    }

    public function test_reader_keeps_the_previous_entire_head_while_final_publication_waits_for_its_lock(): void
    {
        $this->world();
        $first = $this->dispatch('previous');
        $this->drain('previous', $first);
        $next = $this->dispatch('next');
        foreach (['manifest', 'stage-first', 'stage-second', 'reconcile', 'official-first', 'official-second'] as $phase) {
            $this->step('next-'.$phase);
        }
        $worker = null;
        DB::transaction(function () use ($first, $next, &$worker): void {
            DB::table('gov_annual_publications')->where('snapshot_date', '2026-06-30')->lockForUpdate()->sole();
            $worker = $this->console('head-lock', ['government:annual-contingent:work', '--once']);
            $this->waiting('head-lock', $worker);
            $this->assertSame($first->id, $this->annualHead());
            $this->assertSame('building', $next->refresh()->status);
            $this->assertSame(4, $this->memberCount(), 'Both manifests have all members; only the previous head is visible.');
        });
        $this->finished($worker);
        $this->assertSame([$next->id, 'complete'], [$this->annualHead(), $next->refresh()->status]);
        $this->assertSame(2, $this->rows(), 'Atomic head replacement reuses the identical immutable official rows.');
    }

    public function test_generation_select_exemption_cannot_grant_other_tables_frames_or_writes(): void
    {
        $this->world();
        $exemption = new AnnualJurisdictionSqlExemption;
        foreach (['org_school_ministry_history' => 'schoolSnapshot', 'gov_annual_staging' => 'output', 'gov_annual_members' => 'finalize'] as $table => $method) {
            $frame = ['class' => BuildAnnualContingentSnapshotJob::class, 'function' => $method];
            $this->assertTrue($exemption->bypassesSelect($table, [$frame]));
            $this->assertFalse($exemption->bypassesSelect('gov_school_contingent_snapshots', [$frame]));
            $this->assertFalse($exemption->bypassesSelect($table, [['class' => $frame['class'], 'function' => 'workNext']]));
            $this->assertFalse($exemption->bypassesSelect($table, [['class' => self::class, 'function' => $method]]));
            $this->assertFalse($exemption->bypassesSchoolCarrier('delete from '.$table, [], $table, [$frame], DB::connection()));
            try {
                app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DB::table($table)->get());
                $this->fail('Ordinary owner code read across schools through the generation exemption.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('Raw-', $e->getMessage());
            }
        }
    }

    private function step(string $slot, array $options = []): void
    {
        $this->finished($this->console($slot, ['government:annual-contingent:work', '--once'], $options));
    }

    private function drain(string $slot, GovProjectionGeneration $g): void
    {
        for ($i = 0; $i < 12 && $g->refresh()->status !== 'complete'; $i++) {
            $this->step($slot.'-'.$i);
        }
        $this->assertSame('complete', $g->refresh()->status);
    }

    private function annualHead(): ?string
    {
        return DB::table('gov_annual_publications')->where('snapshot_date', '2026-06-30')->value('generation_id');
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
        file_put_contents($fixture, json_encode($options + ['slot' => $slot, 'barrier' => $this->barrier, 'schools' => $this->schools, 'ministry' => $this->ministry], JSON_THROW_ON_ERROR));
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

    private function waitForLeaseExpiry(): void
    {
        $deadline = microtime(true) + 10;
        while (GovProjectionGeneration::query()->where('status', 'building')->where('lease_expires_at', '>', DB::raw('clock_timestamp()'))->exists()) {
            $this->assertLessThan($deadline, microtime(true), 'Killed short lease did not expire.');
            usleep(20_000);
        }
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

    private function stageCount(): int
    {
        return array_sum(array_map(fn (string $school): int => $this->school(fn () => GovAnnualStaging::query()->where('gov_annual_staging.school_id', $school)->count(), $school), $this->schools));
    }

    private function memberCount(): int
    {
        return array_sum(array_map(fn (string $school): int => $this->school(fn () => GovAnnualMember::query()->where('gov_annual_members.school_id', $school)->count(), $school), $this->schools));
    }

    private function school(\Closure $operation, string $school): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), $operation);
    }
}
