<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Invariants;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Ministry\Services\JurisdictionAuthority;
use Government\Domain\Ministry\Services\SchoolJurisdictionService;
use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Synthetic jurisdiction fixtures qualify owner SQL custody only, never a user grant or source completeness. */
final class JurisdictionAuthorityOwnerTest extends ServiceTestCase
{
    private string $school;

    private string $actor;

    private string $ministry;

    private string $barrier;

    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        self::assertSame('government_runtime', $this->pdo()->query('SELECT session_user')->fetchColumn());
        self::assertGreaterThanOrEqual(160000, (int) $this->pdo()->query('SHOW server_version_num')->fetchColumn());
        self::assertLessThan(170000, (int) $this->pdo()->query('SHOW server_version_num')->fetchColumn());
        $this->school = (string) Str::uuid7();
        $this->actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->ministry = Ministry::factory()->create()->id;
        $this->barrier = storage_path('framework/testing/jurisdiction-authority-'.Str::uuid7());
        mkdir($this->barrier, 0o700, true);
    }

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

    public function test_global_cursor_and_local_markers_are_atomic_while_v1_revisions_stay_school_scoped(): void
    {
        $initial = $this->authority()->capture();
        self::assertSame('0', $initial->cursor);
        self::assertSame(['epoch', 'cursor'], array_keys(get_object_vars($initial)));
        $this->change();
        $this->change('2026-06-01');
        $this->change(school: (string) Str::uuid7());
        $cut = $this->authority()->capture();
        self::assertSame($initial->epoch, $cut->epoch);
        self::assertSame('3', $cut->cursor);
        $markers = $this->markers();
        self::assertSame(['1', '2', '2', '3'], array_column($markers, 'cursor'));
        self::assertSame([1, 1, 2, 1], array_column($markers, 'ordinal'));
        self::assertSame(['INSERT', 'UPDATE', 'INSERT', 'INSERT'], array_column($markers, 'operation'));
        self::assertSame(['government_runtime'], array_unique(array_column($markers, 'writer_login')));
        foreach ($markers as $marker) {
            foreach (['before_values', 'after_values'] as $field) {
                if ($marker[$field] !== null) {
                    $values = json_decode($marker[$field], true, flags: JSON_THROW_ON_ERROR);
                    $keys = array_keys($values);
                    sort($keys);
                    self::assertSame(['id', 'ministry_id', 'school_id', 'valid_from', 'valid_to'], $keys);
                }
            }
        }
        $events = array_map(static fn (string $payload): array => json_decode($payload, true, flags: JSON_THROW_ON_ERROR),
            DB::table('carrier_outbox')->where('name', 'gov.school.jurisdiction_changed')->orderBy('created_at')->pluck('payload')->all());
        self::assertSame([1, 2, 1], array_map(static fn (array $e): int => ($e['payload'] ?? $e)['revision'], $events));
        self::assertSame(2, $this->tenant(fn () => app(SchoolJurisdictionService::class)->revision($this->school)));
    }

    public function test_public_service_transfer_is_transactional_even_without_the_action(): void
    {
        $this->change();
        $cut = $this->authority()->capture();
        try {
            $this->tenant(fn () => app(SchoolJurisdictionService::class)->transfer($this->school, (string) Str::uuid7(), $this->actor, '2026-06-01'));
            self::fail('A failed replacement must undo the preceding interval close.');
        } catch (QueryException $error) {
            self::assertSame('23503', $error->errorInfo[0]);
        }
        self::assertTrue($cut->equals($this->authority()->capture()));
        self::assertCount(1, $this->markers());
        self::assertNull($this->tenant(fn () => SchoolMinistryHistory::query()->sole()->valid_to));
        $this->tenant(fn () => app(SchoolJurisdictionService::class)->transfer($this->school, $this->ministry, $this->actor, '2026-06-01'));
        self::assertSame('2', $this->authority()->capture()->cursor);
        self::assertCount(3, $this->markers());
        self::assertSame(1, DB::table('carrier_outbox')->count(), 'Direct service writes use the approved local marker, without inventing a v1 event.');
    }

    public function test_reinstall_binds_functions_to_the_custody_owner_without_runtime_ownership(): void
    {
        // The runner first installs as government_owner; migrate:fresh recreates tables as its administrator.
        // CREATE OR REPLACE alone would retain old definers and fail this regression before a write.
        $rows = $this->pdo()->query(<<<'SQL'
SELECT p.proname, p.prosecdef,
    p.proowner = e.relowner AND p.proowner = c.relowner AND p.proowner = h.relowner AS same_owner,
    pg_has_role(current_user, e.relowner, 'MEMBER') AS runtime_owns
FROM pg_catalog.pg_proc p
JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
CROSS JOIN pg_catalog.pg_class e
CROSS JOIN pg_catalog.pg_class c
CROSS JOIN pg_catalog.pg_class h
WHERE n.nspname = 'government'
    AND p.proname IN ('gov_jurisdiction_authority_begin', 'gov_jurisdiction_authority_capture', 'gov_jurisdiction_authority_custody')
    AND e.oid = 'government.gov_jurisdiction_authority_epoch'::regclass
    AND c.oid = 'government.gov_jurisdiction_authority_changes'::regclass
    AND h.oid = 'government.org_school_ministry_history'::regclass
ORDER BY p.proname
SQL)->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertTrue($row['same_owner']);
            self::assertFalse($row['runtime_owns']);
            self::assertSame($row['proname'] !== 'gov_jurisdiction_authority_custody', $row['prosecdef']);
        }
        $this->change();
        self::assertSame('1', $this->authority()->capture()->cursor);
    }

    public function test_orm_bulk_pdo_upsert_cte_copy_and_delete_paths_all_capture_changes(): void
    {
        $this->tenant(fn () => SchoolMinistryHistory::query()->create($this->row()));
        $this->tenant(fn () => SchoolMinistryHistory::query()->where('school_id', $this->school)->update(['valid_to' => '2026-02-01']));
        $rows = [$this->row((string) Str::uuid7()), $this->row((string) Str::uuid7())];
        $statement = $this->pdo()->prepare('INSERT INTO government.org_school_ministry_history (id,school_id,ministry_id,valid_from,created_by) VALUES (?,?,?,?,?),(?,?,?,?,?)');
        $statement->execute([...array_values($rows[0]), ...array_values($rows[1])]);
        $upsert = $this->pdo()->prepare("INSERT INTO government.org_school_ministry_history (id,school_id,ministry_id,valid_from,created_by) VALUES (?,?,?,?,?) ON CONFLICT (id) DO UPDATE SET valid_to = '2026-03-01'");
        $upsert->execute(array_values($rows[0]));
        $this->pdo()->prepare("WITH corrected AS (UPDATE government.org_school_ministry_history SET valid_to = '2026-04-01' WHERE id = ? RETURNING id) SELECT * FROM corrected")->execute([$rows[1]['id']]);
        self::assertTrue($this->observer()->copyFromArray('government.org_school_ministry_history',
            [implode("\t", array_values($this->row((string) Str::uuid7())))], "\t", '\\N', 'id,school_id,ministry_id,valid_from,created_by'));
        $this->pdo()->exec('DELETE FROM government.org_school_ministry_history');
        self::assertSame('7', $this->authority()->capture()->cursor);
        $markers = $this->markers();
        self::assertCount(11, $markers);
        self::assertCount(4, array_filter($markers, static fn (array $m): bool => $m['operation'] === 'DELETE' && $m['after_values'] === null && $m['before_values'] !== null));
        self::assertSame(0, DB::table('carrier_outbox')->count());
    }

    public function test_outer_rollback_publish_failure_and_canonical_guard_failure_undo_all_custody(): void
    {
        $cut = $this->authority()->capture();
        try {
            DB::transaction(function (): void {
                $this->change();
                $this->change('2026-06-01');
                self::assertSame(['1', '1', '1'], array_column($this->markers(), 'cursor'));
                try {
                    $this->authority()->capture();
                    self::fail('A provisional own write must not be returned as a committed cut.');
                } catch (LogicException $e) {
                    self::assertStringContainsString('uncommitted', $e->getMessage());
                }
                throw new RuntimeException('rollback fixture');
            });
        } catch (RuntimeException $e) {
            self::assertSame('rollback fixture', $e->getMessage());
        }
        try {
            $this->tenant(fn () => (new ChangeSchoolJurisdiction(events: static fn () => throw new RuntimeException('publish fixture')))
                ->execute($this->school, $this->ministry, $this->actor, '2026-01-01'));
            self::fail('The action must roll back a failed event publication.');
        } catch (RuntimeException $e) {
            self::assertSame('publish fixture', $e->getMessage());
        }
        $invalid = $this->row();
        $invalid['created_by'] = (string) Str::uuid7();
        $this->denied(fn () => $this->pdo()->prepare('INSERT INTO government.org_school_ministry_history (id,school_id,ministry_id,valid_from,created_by) VALUES (?,?,?,?,?)')->execute(array_values($invalid)));
        self::assertTrue($cut->equals($this->authority()->capture()));
        self::assertSame([], $this->markers());
        self::assertSame(0, DB::table('carrier_outbox')->count());
        self::assertSame(0, (int) $this->pdo()->query('SELECT count(*) FROM government.org_school_ministry_history')->fetchColumn());
    }

    public function test_runtime_crud_regrants_cannot_forge_reset_remove_or_bypass_the_fence(): void
    {
        $this->change();
        $cut = $this->authority()->capture();
        $markers = $this->markers();
        foreach ([
            'UPDATE government.gov_jurisdiction_authority_epoch SET cursor = cursor + 1',
            'UPDATE government.gov_jurisdiction_authority_epoch SET cursor = 0',
            'UPDATE government.gov_jurisdiction_authority_epoch SET epoch = gen_random_uuid()',
            'DELETE FROM government.gov_jurisdiction_authority_epoch',
            'INSERT INTO government.gov_jurisdiction_authority_epoch VALUES (true, gen_random_uuid(), 0, NULL, 0)',
            'TRUNCATE government.gov_jurisdiction_authority_epoch',
            'UPDATE government.gov_jurisdiction_authority_changes SET writer_login = current_user',
            'DELETE FROM government.gov_jurisdiction_authority_changes',
            'INSERT INTO government.gov_jurisdiction_authority_changes SELECT * FROM government.gov_jurisdiction_authority_changes',
            'TRUNCATE government.gov_jurisdiction_authority_changes',
            'TRUNCATE government.org_school_ministry_history',
            'ALTER TABLE government.org_school_ministry_history DISABLE TRIGGER ALL',
            'ALTER TABLE government.gov_jurisdiction_authority_epoch DISABLE TRIGGER ALL',
            'ALTER FUNCTION government.gov_jurisdiction_authority_begin() OWNER TO government_runtime',
            'ALTER FUNCTION government.gov_jurisdiction_authority_capture() OWNER TO government_runtime',
            "SET session_replication_role = 'replica'",
            'SET ROLE government_owner',
            'SELECT government.gov_jurisdiction_authority_begin()',
            'SELECT government.gov_jurisdiction_authority_capture()',
            'SELECT government.gov_jurisdiction_authority_custody()',
        ] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
        }
        self::assertTrue($cut->equals($this->authority()->capture()));
        self::assertSame($markers, $this->markers());
    }

    #[DataProvider('writerOutcomes')]
    public function test_writers_cannot_overtake_an_uncommitted_transaction(bool $commit): void
    {
        $this->change();
        $other = (string) Str::uuid7();
        $this->change(school: $other);
        $observer = $this->observer();
        DB::beginTransaction();
        try {
            $this->pdo()->prepare("UPDATE government.org_school_ministry_history SET valid_to = '2026-06-01' WHERE school_id = ?")->execute([$this->school]);
            $worker = $this->worker('second', ['sql' => "UPDATE government.org_school_ministry_history SET valid_to = '2026-07-01' WHERE school_id = ?", 'bindings' => [$other]]);
            $this->waiting('second', $worker);
            self::assertSame('2', $observer->query('SELECT cursor::text FROM government.gov_jurisdiction_authority_epoch')->fetchColumn());
            self::assertSame(2, (int) $observer->query('SELECT count(*) FROM government.gov_jurisdiction_authority_changes')->fetchColumn());
            self::assertFalse(is_file($this->barrier.'/second.mutated'));
            $commit ? DB::commit() : DB::rollBack();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $result = $this->finished($worker);
        self::assertSame($commit ? '4' : '3', $result['cursor']);
        self::assertSame($commit ? ['1', '2', '3', '4'] : ['1', '2', '3'], array_column($this->markers(), 'cursor'));
    }

    public static function writerOutcomes(): array
    {
        return ['commit' => [true], 'rollback' => [false]];
    }

    public function test_definer_functions_cannot_capture_a_different_relation_even_with_an_owner_installed_trigger(): void
    {
        $this->change();
        $cut = $this->authority()->capture();
        OwnerRuntimeFixture::restore();
        // Explicit malicious registration fixture, installed by the test administrator, not runtime authority.
        DB::unprepared(<<<'SQL'
CREATE TABLE government.gov_authority_begin_fixture (LIKE government.org_school_ministry_history);
CREATE TABLE government.gov_authority_capture_fixture (LIKE government.org_school_ministry_history);
CREATE TRIGGER bad_begin BEFORE INSERT ON government.gov_authority_begin_fixture
    FOR EACH STATEMENT EXECUTE FUNCTION government.gov_jurisdiction_authority_begin();
CREATE TRIGGER bad_capture AFTER INSERT ON government.gov_authority_capture_fixture
    FOR EACH ROW EXECUTE FUNCTION government.gov_jurisdiction_authority_capture();
SQL);
        OwnerRuntimeFixture::connect();
        foreach (['begin', 'capture'] as $kind) {
            try {
                DB::transaction(function () use ($kind): void {
                    $this->pdo()->prepare("UPDATE government.org_school_ministry_history SET valid_to = '2026-06-01' WHERE school_id = ?")->execute([$this->school]);
                    $this->pdo()->prepare('INSERT INTO government.gov_authority_'.$kind.'_fixture (id,school_id,ministry_id,valid_from,created_by) VALUES (?,?,?,?,?)')->execute(array_values($this->row()));
                });
                self::fail('A definer function accepted an unregistered relation.');
            } catch (PDOException $e) {
                self::assertStringContainsString('Unregistered jurisdiction authority writer', $e->getMessage());
            }
        }
        self::assertTrue($cut->equals($this->authority()->capture()));
        self::assertCount(1, $this->markers());
    }

    public function test_concurrent_first_assignments_lock_before_the_empty_service_read(): void
    {
        $first = $this->worker('first', ['mode' => 'transfer', 'hold' => true, 'from' => '2026-01-01']);
        $this->await(fn (): bool => is_file($this->barrier.'/first.mutated'), $first);
        $second = $this->worker('second', ['mode' => 'transfer', 'from' => '2026-06-01']);
        $this->waiting('second', $second);
        touch($this->barrier.'/first.release');
        self::assertSame('2', $this->finished($second)['cursor']);
        $this->finished($first);
        self::assertSame(['1', '2', '2'], array_column($this->markers(), 'cursor'));
        self::assertSame(['2026-06-01', null], $this->tenant(fn () => SchoolMinistryHistory::query()->orderBy('valid_from')->get()->map(fn ($r) => $r->valid_to?->toDateString())->all()));
    }

    public function test_cut_fence_blocks_writers_and_rejects_stale_and_foreign_epoch_cuts(): void
    {
        $this->change();
        $cut = $this->authority()->capture();
        $worker = null;
        $this->authority()->withCurrentCut($cut, function () use (&$worker): void {
            $worker = $this->worker('fenced', ['sql' => "UPDATE government.org_school_ministry_history SET valid_to = '2026-06-01' WHERE school_id = ?", 'bindings' => [$this->school]]);
            $this->waiting('fenced', $worker);
            self::assertFalse(is_file($this->barrier.'/fenced.mutated'));
            Ministry::query()->whereKey($this->ministry)->update(['updated_at' => now()]);
        });
        self::assertSame('2', $this->finished($worker)['cursor']);
        foreach ([$cut, new JurisdictionAuthorityCut((string) Str::uuid7(), '2')] as $stale) {
            $entered = false;
            try {
                $this->authority()->withCurrentCut($stale, function () use (&$entered): void { $entered = true; });
                self::fail('A stale or foreign-epoch cut entered the SQL commit fence.');
            } catch (LogicException $e) {
                self::assertStringContainsString('stale', $e->getMessage());
            }
            self::assertFalse($entered);
        }
    }

    public function test_reentrant_mutation_and_savepoint_rollback_cannot_escape_a_cut_fence(): void
    {
        $this->change();
        $cut = $this->authority()->capture();
        try {
            $this->authority()->withCurrentCut($cut, function (): void {
                $this->pdo()->prepare("UPDATE government.org_school_ministry_history SET valid_to = '2026-06-01' WHERE school_id = ?")->execute([$this->school]);
            });
            self::fail('A callback changed authority while using an old cut.');
        } catch (LogicException $e) {
            self::assertStringContainsString('uncommitted', $e->getMessage());
        }
        self::assertTrue($cut->equals($this->authority()->capture()));
        DB::transaction(function (): void {
            $this->change('2026-04-01');
            try {
                DB::transaction(function (): void {
                    $this->change('2026-05-01');
                    throw new RuntimeException('savepoint fixture');
                });
            } catch (RuntimeException) {
            }
            $this->change('2026-06-01');
        });
        self::assertSame('2', $this->authority()->capture()->cursor);
        self::assertSame([1, 1, 2, 3, 4], array_column($this->markers(), 'ordinal'));
        self::assertSame(['2026-01-01', '2026-04-01', '2026-06-01'], $this->tenant(fn () => SchoolMinistryHistory::query()->orderBy('valid_from')->get()->map(fn ($r) => $r->valid_from->toDateString())->all()));
    }

    public function test_install_preserves_legacy_rows_without_inventing_history_and_used_custody_blocks_downgrade(): void
    {
        $old = $this->authority()->capture();
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_07_000000_create_jurisdiction_authority_cut.php';
        DB::transaction(fn () => $migration->down());
        // A pre-install row has no captured versions and must remain distinguishable from future capture.
        $row = $this->row();
        OwnerRuntimeFixture::connect();
        DB::connection()->getPdo()->prepare('INSERT INTO government.org_school_ministry_history (id,school_id,ministry_id,valid_from,created_by) VALUES (?,?,?,?,?)')->execute(array_values($row));
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $migration->up());
        OwnerRuntimeFixture::connect();
        $fresh = $this->authority()->capture();
        self::assertNotSame($old->epoch, $fresh->epoch);
        self::assertSame('0', $fresh->cursor);
        self::assertSame([], $this->markers());
        self::assertSame(1, (int) $this->pdo()->query('SELECT count(*) FROM government.org_school_ministry_history')->fetchColumn());
        $this->pdo()->prepare('DELETE FROM government.org_school_ministry_history WHERE id = ?')->execute([$row['id']]);
        self::assertSame('1', $this->authority()->capture()->cursor);
        self::assertSame('DELETE', $this->markers()[0]['operation']);
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            self::fail('Used authority evidence was discarded by downgrade.');
        } catch (LogicException $e) {
            self::assertStringContainsString('used jurisdiction authority custody', $e->getMessage());
        }
        OwnerRuntimeFixture::connect();
        self::assertSame('1', $this->authority()->capture()->cursor);
        self::assertCount(1, $this->markers());
    }

    private function authority(): JurisdictionAuthority
    {
        return app(JurisdictionAuthority::class);
    }

    private function pdo(): PDO
    {
        return DB::connection()->getPdo();
    }

    private function observer(): \Pdo\Pgsql
    {
        $c = DB::connection()->getConfig();

        return \Pdo\Pgsql::connect("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function markers(): array
    {
        return $this->pdo()->query('SELECT epoch::text, cursor::text, ordinal, operation, history_id::text, before_values::text, after_values::text, writer_login::text FROM government.gov_jurisdiction_authority_changes ORDER BY government.gov_jurisdiction_authority_changes.cursor, ordinal')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function row(?string $school = null): array
    {
        return ['id' => (string) Str::uuid7(), 'school_id' => $school ?? $this->school, 'ministry_id' => $this->ministry,
            'valid_from' => '2026-01-01', 'created_by' => $this->actor];
    }

    private function change(string $from = '2026-01-01', ?string $school = null): void
    {
        $school ??= $this->school;
        $this->tenant(fn () => app(ChangeSchoolJurisdiction::class)->execute($school, $this->ministry, $this->actor, $from), $school);
    }

    private function tenant(Closure $run, ?string $school = null): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school ?? $this->school), $run);
    }

    private function denied(Closure $run): void
    {
        try {
            DB::transaction($run);
            self::fail('Owner runtime bypassed jurisdiction authority custody.');
        } catch (PDOException|QueryException $e) {
            self::assertNotEmpty($e->getCode());
        }
    }

    private function worker(string $slot, array $input): Process
    {
        $input += ['connection' => DB::connection()->getConfig(), 'slot' => $slot,
            'school' => $this->school, 'ministry' => $this->ministry, 'actor' => $this->actor, 'barrier' => $this->barrier];
        $process = new Process([PHP_BINARY, __DIR__.'/Fixtures/jurisdiction-authority-worker.php'], getenv('EDUFY_TEST_APP'),
            ['EDUFY_AUTHORITY_WORKER' => json_encode($input, JSON_THROW_ON_ERROR)], timeout: 35);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }

    private function waiting(string $slot, Process $worker): void
    {
        $this->await(function () use ($slot): bool {
            DB::select('SELECT pg_stat_clear_snapshot()');

            return (bool) DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND application_name = ? AND wait_event_type = 'Lock') AS waiting", ['authority-'.$slot])->waiting;
        }, $worker);
    }

    private function await(Closure $condition, Process $worker): void
    {
        $deadline = microtime(true) + 20;
        while (! $condition()) {
            $worker->checkTimeout();
            self::assertTrue($worker->isRunning(), $worker->getErrorOutput());
            self::assertLessThan($deadline, microtime(true), 'Authority worker barrier timed out');
            usleep(10000);
        }
    }

    private function finished(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('government_runtime', $result['login']);

        return $result;
    }
}
