<?php

declare(strict_types=1);

namespace Clubs\Tests\Feature\Visibility;

use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Tests\Support\ClubVisibilityFixtures;
use Clubs\Tests\Support\OwnerDoubles;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/Support/functions.php';
require_once dirname(__DIR__, 2).'/Support/ClubVisibilityFixtures.php';

/**
 * D21 owner revision under real concurrency: independent school_runtime connections of separate processes write the
 * same verification through the owner's own paths while the database advances the persisted revision. No lost
 * increment, a waiting writer recomputes from the committed row, a revision captured earlier is stale afterwards,
 * and the migration gives every existing row the explicit baseline 1.
 */
final class ClubVisibilityConcurrencyTest extends ServiceTestCase
{
    use ClubVisibilityFixtures, CommittedDatabase;

    private const string TYPE = ClubStaffVerification::class;

    private const string WORKER = __DIR__.'/../../Fixtures/club-visibility-worker.php';

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    private function asRuntime(): void
    {
        OwnerRuntimeFixture::connect();
        OwnerDoubles::bind();
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->allowVisibilityCaller();
    }

    /** Independent connection with the credentials of a configured connection (operational SQL outside the tenant guard). */
    private function pdo(string $connection): \PDO
    {
        $config = DB::connection($connection)->getConfig();

        return new \PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'], $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /** @param array<string, mixed> $input */
    private function worker(array $input): Process
    {
        $config = DB::connection()->getConfig();

        return new Process([PHP_BINARY, self::WORKER, json_encode($input, JSON_THROW_ON_ERROR)], dirname(self::WORKER), [
            'CV_HOST' => (string) $config['host'], 'CV_PORT' => (string) $config['port'], 'CV_DATABASE' => (string) $config['database'],
            'CV_USER' => (string) $config['username'], 'CV_PASSWORD' => (string) $config['password'],
        ], timeout: 60);
    }

    /** @return array{school: string, applicant: string, alternate: string, ids: array{club: string, staff: string, verification: string}} */
    private function world(): array
    {
        $school = $this->newSchool();
        [$applicant, $alternate] = [$this->account(), $this->account()];

        return ['school' => $school, 'applicant' => $applicant, 'alternate' => $alternate, 'ids' => $this->verificationOf($school, $applicant)];
    }

    /** @param list<Process> $processes */
    private function awaitReady(array $processes, string $barrier, int $count): void
    {
        $deadline = microtime(true) + 30;
        while (count(glob($barrier.'.ready.*') ?: []) < $count) {
            foreach ($processes as $process) {
                if (! $process->isRunning() && ! $process->isSuccessful()) {
                    self::fail('worker failed before the barrier: '.$process->getErrorOutput().$process->getOutput());
                }
            }
            if (microtime(true) > $deadline) {
                self::fail('workers did not reach the barrier');
            }
            usleep(5_000);
        }
    }

    public function test_concurrent_owner_bulk_and_staff_writers_lose_no_increment(): void
    {
        $this->asRuntime();
        $world = $this->world();
        $verification = $world['ids']['verification'];
        $before = (int) $this->checkVisibility(self::TYPE, $verification, $world['applicant'], $world['school'], 'downloads.authorize')->json('data.result.revision');
        self::assertSame(1, $before);
        $barrier = sys_get_temp_dir().'/club-visibility-'.Str::uuid();
        $plan = [
            ['side' => 'owner-a', 'kind' => 'owner', 'iterations' => 150],
            ['side' => 'owner-b', 'kind' => 'owner', 'iterations' => 150],
            ['side' => 'bulk-a', 'kind' => 'bulk', 'iterations' => 150],
            ['side' => 'staff-a', 'kind' => 'staff', 'iterations' => 40],
        ];
        $processes = [];
        try {
            foreach ($plan as $each) {
                $processes[$each['side']] = $this->worker($each + ['mode' => 'race', 'barrier' => $barrier, 'verification' => $verification,
                    'staff' => $world['ids']['staff'], 'accounts' => [$world['alternate'], $world['applicant']]]);
                $processes[$each['side']]->start();
            }
            $this->awaitReady($processes, $barrier, count($plan));
            touch($barrier.'.go');
            $reports = [];
            foreach ($processes as $side => $process) {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $side.': '.$process->getErrorOutput().$process->getOutput());
                $reports[$side] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['revisions'];
            }
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
            foreach (glob($barrier.'.*') ?: [] as $file) {
                unlink($file);
            }
        }

        $written = 150 + 150 + 150 + 40;
        $final = $this->persistedRevision($verification, $world['school']);
        self::assertSame(1 + $written, $final, 'every committed owner or linked-staff change advanced the persisted revision exactly once');
        // Revisions handed out to the verification writers are unique (nothing was computed twice) and increase per writer.
        $handedOut = array_merge($reports['owner-a'], $reports['owner-b'], $reports['bulk-a']);
        self::assertCount(450, $handedOut);
        self::assertCount(450, array_unique($handedOut), 'no two writers received the same revision');
        self::assertGreaterThanOrEqual(2, min($handedOut), 'every revision handed out is above the baseline');
        self::assertLessThanOrEqual($final, max($handedOut));
        foreach (['owner-a', 'owner-b', 'bulk-a'] as $side) {
            $sorted = $reports[$side];
            sort($sorted);
            self::assertSame($sorted, $reports[$side], $side.' sees a strictly increasing revision');
        }
        // The writers really overlapped: the revision order alternates between different writers many times.
        $owners = [];
        foreach (['owner-a', 'owner-b', 'bulk-a'] as $side) {
            foreach ($reports[$side] as $revision) {
                $owners[$revision] = $side;
            }
        }
        ksort($owners);
        $switches = 0;
        $last = null;
        foreach ($owners as $side) {
            $switches += $last !== null && $last !== $side ? 1 : 0;
            $last = $side;
        }
        self::assertGreaterThan(10, $switches, 'the writers interleaved on the database ('.$switches.' switches)');

        $answer = $this->checkVisibility(self::TYPE, $verification, $world['applicant'], $world['school'], 'downloads.authorize')->json('data.result');
        self::assertSame($final, $answer['revision']);
        // A revision captured before the race no longer matches (Files compares it exactly); two reads without a write match.
        self::assertNotSame($before, $answer['revision'], 'the earlier revision is stale');
        self::assertSame($answer, $this->checkVisibility(self::TYPE, $verification, $world['applicant'], $world['school'], 'downloads.authorize')->json('data.result'));
    }

    public function test_a_blocked_writer_recomputes_from_the_committed_row(): void
    {
        $this->asRuntime();
        $world = $this->world();
        $verification = $world['ids']['verification'];
        $barrier = sys_get_temp_dir().'/club-visibility-'.Str::uuid();
        $holder = $this->worker(['mode' => 'hold', 'side' => 'holder', 'barrier' => $barrier, 'verification' => $verification]);
        $waiter = $this->worker(['mode' => 'blocked', 'side' => 'waiter', 'barrier' => $barrier, 'verification' => $verification]);
        try {
            $waiter->start();
            $holder->start();
            $deadline = microtime(true) + 30;
            while (! is_file($barrier.'.starting')) {
                if (! $holder->isRunning() && ! $holder->isSuccessful() || microtime(true) > $deadline) {
                    self::fail('holder did not take the row: '.$holder->getErrorOutput().$holder->getOutput());
                }
                usleep(5_000);
            }
            // The waiter is queued on the row lock held by the uncommitted holder (observed in PostgreSQL, not assumed).
            $deadline = microtime(true) + 30;
            $waiting = false;
            while (! $waiting) {
                $waiting = (int) $this->pdo('fixture_admin')->query("SELECT count(*) FROM pg_stat_activity WHERE application_name = 'edufy-club-visibility-waiter' AND wait_event_type = 'Lock'")->fetchColumn() > 0;
                if (! $waiting && (! $waiter->isRunning() || microtime(true) > $deadline)) {
                    self::fail('the second writer was not blocked by the first: '.$waiter->getErrorOutput().$waiter->getOutput());
                }
                usleep(10_000);
            }
            self::assertSame(1, $this->persistedRevision($verification, $world['school']), 'nothing is committed while the holder is open');
            touch($barrier.'.release');
            $holder->wait();
            $waiter->wait();
        } finally {
            $holder->stop();
            $waiter->stop();
            foreach (glob($barrier.'.*') ?: [] as $file) {
                unlink($file);
            }
        }

        self::assertTrue($holder->isSuccessful(), $holder->getErrorOutput().$holder->getOutput());
        self::assertTrue($waiter->isSuccessful(), $waiter->getErrorOutput().$waiter->getOutput());
        self::assertSame([2], json_decode($holder->getOutput(), true, flags: JSON_THROW_ON_ERROR)['revisions']);
        self::assertSame([3], json_decode($waiter->getOutput(), true, flags: JSON_THROW_ON_ERROR)['revisions'], 'the waiting writer recomputed from the committed revision, not from its snapshot');
        self::assertSame(3, $this->persistedRevision($verification, $world['school']));
    }

    public function test_the_migration_gives_every_existing_row_the_explicit_baseline_and_rolls_back_cleanly(): void
    {
        OwnerDoubles::bind();
        $migration = dirname(__DIR__, 3).'/database/migrations/2026_10_21_100000_add_revision_to_org_club_staff_verifications.php';
        $school = $this->newSchool();
        [$one, $two] = [$this->account(), $this->account()];
        $a = $this->verificationOf($school, $one);
        $b = $this->verificationOf(null, $two, 'approved');
        $tenant = app(TenantContext::class);
        $tenant->runFor(new TenantKey('school', $school), fn () => ClubStaffVerification::query()->whereKey($a['verification'])->update(['review_notes' => 'changed']));
        $tenant->runFor(new TenantKey('school', $school), fn () => ClubStaffVerification::query()->whereKey($a['verification'])->update(['review_notes' => 'changed again']));
        self::assertSame(3, $this->persistedRevision($a['verification'], $school));

        // Roll the owner revision back: rows keep their data, the column, both triggers and both functions are gone.
        self::assertSame(0, Artisan::call('migrate:rollback', ['--path' => $migration, '--realpath' => true, '--force' => true]));
        self::assertFalse(Schema::hasColumn('org_club_staff_verifications', 'revision'));
        $catalog = fn (string $sql, array $bindings = []): array => (function () use ($sql, $bindings): array {
            $statement = $this->pdo('pgsql')->prepare($sql);
            $statement->execute($bindings);

            return $statement->fetchAll(\PDO::FETCH_ASSOC);
        })();
        $triggers = "SELECT tgname FROM pg_trigger WHERE tgname IN ('club_verification_revision', 'club_staff_revision') AND NOT tgisinternal";
        self::assertSame([], $catalog($triggers));
        self::assertSame([], $catalog("SELECT proname FROM pg_proc WHERE proname IN ('club_verification_revision_guard', 'club_staff_revision_cascade')"));
        self::assertSame(2, (int) $catalog('SELECT count(*) AS n FROM school.org_club_staff_verifications WHERE id IN (?, ?)', [$a['verification'], $b['verification']])[0]['n']);

        // Existing rows predate the column: re-applying the migration stamps the baseline 1 on all of them.
        self::assertSame(0, Artisan::call('migrate', ['--path' => $migration, '--realpath' => true, '--force' => true]));
        self::assertTrue(Schema::hasColumn('org_club_staff_verifications', 'revision'));
        $rows = $catalog('SELECT id, revision FROM school.org_club_staff_verifications WHERE id IN (?, ?) ORDER BY id', [$a['verification'], $b['verification']]);
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame(1, (int) $row['revision'], 'explicit baseline for an existing row');
        }
        $column = $catalog("SELECT is_nullable, column_default, data_type FROM information_schema.columns WHERE table_name = 'org_club_staff_verifications' AND column_name = 'revision' AND table_schema = 'school'")[0];
        self::assertSame(['NO', '1', 'bigint'], [$column['is_nullable'], $column['column_default'], $column['data_type']]);
        self::assertCount(2, $catalog($triggers));

        // The re-applied triggers work: the next change is baseline + 1 for the verification and for its linked staff.
        $this->asRuntime();
        $tenant->runFor(new TenantKey('school', $school), fn () => ClubStaffVerification::query()->whereKey($a['verification'])->update(['review_notes' => 'after']));
        self::assertSame(2, $this->persistedRevision($a['verification'], $school));
        $tenant->runFor(new TenantKey('school', $school), fn () => ClubStaff::query()->whereKey($a['staff'])->update(['user_id' => $two]));
        self::assertSame(3, $this->persistedRevision($a['verification'], $school));
        self::assertSame(1, $this->persistedRevision($b['verification'], null));
    }
}
