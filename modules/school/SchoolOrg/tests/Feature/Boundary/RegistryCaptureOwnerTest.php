<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Boundary;

use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\InboxDeduplicator;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SchoolOrg\Application\Government\ApplyJurisdictionChanged;
use SchoolOrg\Application\Onboarding\EnsureSchool;
use SchoolOrg\Application\Ports\Government\TerritoryReader;
use SchoolOrg\Application\Ports\Government\TerritorySelection;
use SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer;
use SchoolOrg\Contracts\SchoolMinistryDenormWriter;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Registry\RegistryCapture;
use SchoolOrg\Infrastructure\Messaging\JurisdictionChangedConsumer;
use SchoolOrg\Infrastructure\SchoolMinistryDenormEloquentWriter;
use Symfony\Component\Process\Process;

/** Synthetic institution/authority fixtures qualify local SQL capture only, never source or policy admission. */
final class RegistryCaptureOwnerTest extends ServiceTestCase
{
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        self::assertSame('school_runtime', $this->pdo()->query('SELECT session_user')->fetchColumn());
        $version = (int) $this->pdo()->query('SHOW server_version_num')->fetchColumn();
        self::assertGreaterThanOrEqual(160000, $version);
        self::assertLessThan(170000, $version);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if ($process->isRunning()) {
                $process->stop(0, 9);
            }
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_orm_bulk_pdo_upsert_cte_copy_identity_change_and_delete_have_atomic_minimal_markers(): void
    {
        $initial = $this->capture()->capture();
        self::assertSame('0', $initial->cursor);
        $school = School::factory()->create(['contact_email' => 'sensitive@example.invalid', 'settings' => ['secret' => 'never-captured']]);
        School::query()->whereKey($school->id)->update(['is_active' => false]);
        $a = (string) Str::uuid7();
        $b = (string) Str::uuid7();
        $this->pdo()->prepare('INSERT INTO school.org_schools (id,name) VALUES (?,?),(?,?)')->execute([$a, 'A', $b, 'B']);
        $this->pdo()->prepare("INSERT INTO school.org_schools (id,name) VALUES (?,?) ON CONFLICT (id) DO UPDATE SET timezone = 'UTC'")->execute([$a, 'A']);
        $this->pdo()->prepare("WITH changed AS (UPDATE school.org_schools SET is_active = false WHERE id = ? RETURNING id) SELECT * FROM changed")->execute([$b]);
        $copied = (string) Str::uuid7();
        self::assertTrue($this->observer()->copyFromArray('school.org_schools', [$copied."\tCopied"], "\t", '\N', 'id,name'));
        $renamed = (string) Str::uuid7();
        $this->pdo()->prepare('UPDATE school.org_schools SET id = ? WHERE id = ?')->execute([$renamed, $b]);
        $this->pdo()->exec('DELETE FROM school.org_schools');
        self::assertSame('8', $this->capture()->capture()->cursor);
        self::assertSame($initial->epoch, $this->capture()->capture()->epoch);
        $markers = $this->markers();
        self::assertCount(12, $markers);
        self::assertSame(['1', '2', '3', '3', '4', '5', '6', '7', '8', '8', '8', '8'], array_column($markers, 'cursor'));
        self::assertSame([1, 1, 1, 2, 1, 1, 1, 1, 1, 2, 3, 4], array_column($markers, 'ordinal'));
        self::assertSame($b, $markers[7]['before_school_id']);
        self::assertSame($renamed, $markers[7]['after_school_id']);
        foreach ($markers as $marker) {
            self::assertSame(['epoch', 'cursor', 'ordinal', 'operation', 'before_school_id', 'after_school_id'], array_keys($marker));
        }
        foreach (array_slice($markers, -4) as $marker) {
            self::assertSame('DELETE', $marker['operation']);
            self::assertNotNull($marker['before_school_id']);
            self::assertNull($marker['after_school_id']);
        }
        self::assertStringNotContainsString('sensitive', json_encode($markers, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('never-captured', json_encode($markers, JSON_THROW_ON_ERROR));
        $this->assertUnknown();
    }

    public function test_onboarding_retry_denial_and_failed_audit_preserve_capture_atomicity(): void
    {
        // Explicit authority/territory doubles: neither is production admission.
        $territories = new class implements TerritoryReader
        {
            public function activePair(string $countryCode, string $regionCode): ?TerritorySelection
            {
                return new TerritorySelection('01920000-0000-7000-8000-000000000001', '01920000-0000-7000-8000-000000000002', $countryCode, $regionCode);
            }
        };
        $authorizer = new class implements SchoolCreationAuthorizer
        {
            public function assertAllowed(string $actorId, string $countryId): void {}
        };
        // Same explicit synthetic actor fixture as OnboardSchoolCommandTest; no Identity grant is qualified.
        $actor = (string) Str::uuid7();
        $ensure = new EnsureSchool($territories, $authorizer);
        $id = $ensure->ensure($actor, 'RU', 'RU-MOW', 'captured-school');
        self::assertSame($id, $ensure->ensure($actor, 'RU', 'RU-MOW', 'captured-school'));
        $cut = $this->capture()->capture();
        self::assertSame('1', $cut->cursor);
        self::assertCount(1, $this->markers());
        $failing = new EnsureSchool($territories, $authorizer, audit: static fn () => throw new RuntimeException('audit fault fixture'));
        try {
            $failing->ensure($actor, 'RU', 'RU-MOW', 'failed-school');
            self::fail('An audit failure committed registry capture.');
        } catch (RuntimeException $error) {
            self::assertSame('audit fault fixture', $error->getMessage());
        }
        $denied = new EnsureSchool($territories, authorizer: static fn () => throw new RuntimeException('denied fixture'));
        try {
            $denied->ensure($actor, 'RU', 'RU-MOW', 'denied-school');
            self::fail('Denied onboarding wrote a school.');
        } catch (RuntimeException $error) {
            self::assertSame('denied fixture', $error->getMessage());
        }
        self::assertTrue($cut->equals($this->capture()->capture()));
        self::assertCount(1, $this->markers());
        self::assertSame(1, School::query()->count());
    }

    public function test_government_projection_inbox_markers_and_rollback_share_the_owner_transaction(): void
    {
        $school = School::factory()->create();
        $event = new EventEnvelopeData((string) Str::uuid7(), JurisdictionChangedConsumer::NAME, 1, new DateTimeImmutable, $school->id,
            ['type' => 'system', 'id' => null], ['school_id' => $school->id, 'ministry_id' => (string) Str::uuid7(),
                'history_id' => (string) Str::uuid7(), 'revision' => 1, 'valid_from' => '2026-11-07']);
        $tenant = app(TenantContext::class);
        $deliver = fn (SchoolMinistryDenormWriter $writer) => $tenant->runFor(new TenantKey('school', $school->id),
            fn () => (new JurisdictionChangedConsumer(new InboxDeduplicator, new ApplyJurisdictionChanged($tenant, $writer), $tenant))->handle($event));
        $cut = $this->capture()->capture();
        try {
            $deliver(new class implements SchoolMinistryDenormWriter
            {
                public function applyJurisdiction(string $schoolId, string $ministryId, int $revision): bool
                {
                    (new SchoolMinistryDenormEloquentWriter)->applyJurisdiction($schoolId, $ministryId, $revision);
                    throw new RuntimeException('projection fault fixture');
                }
            });
            self::fail('Projection failure committed capture or inbox.');
        } catch (RuntimeException $error) {
            self::assertSame('projection fault fixture', $error->getMessage());
        }
        self::assertTrue($cut->equals($this->capture()->capture()));
        self::assertSame(0, DB::table('carrier_inbox')->count());
        self::assertSame('applied', $deliver(new SchoolMinistryDenormEloquentWriter));
        self::assertSame('2', $this->capture()->capture()->cursor);
        self::assertSame('duplicate', $deliver(new SchoolMinistryDenormEloquentWriter));
        self::assertSame('2', $this->capture()->capture()->cursor);
        self::assertSame(1, DB::table('carrier_inbox')->count());
        self::assertCount(2, $this->markers());
        self::assertFalse((new SchoolMinistryDenormEloquentWriter)->applyJurisdiction($school->id, (string) Str::uuid7(), 1));
        self::assertSame('3', $this->capture()->capture()->cursor); // Empty statement may advance the fence, never fabricate a row marker.
        self::assertCount(2, $this->markers());
    }

    public function test_rollback_savepoints_and_failed_constraints_undo_counter_markers_and_census_together(): void
    {
        $school = School::factory()->create();
        $cut = $this->capture()->capture();
        $generation = DB::table('org_school_census_generation')->value('generation');
        DB::beginTransaction();
        try {
            $this->pdo()->exec("UPDATE school.org_schools SET timezone = 'UTC'");
            try {
                $this->capture()->capture();
                self::fail('A provisional mutation became a committed cut.');
            } catch (LogicException $error) {
                self::assertStringContainsString('uncommitted', $error->getMessage());
            }
        } finally {
            DB::rollBack();
        }
        self::assertTrue($cut->equals($this->capture()->capture()));
        self::assertSame($generation, DB::table('org_school_census_generation')->value('generation'));
        $this->denied(fn () => $this->pdo()->prepare('UPDATE school.org_schools SET network_id = ? WHERE id = ?')->execute([(string) Str::uuid7(), $school->id]));
        self::assertTrue($cut->equals($this->capture()->capture()));
        DB::transaction(function (): void {
            $this->pdo()->exec("UPDATE school.org_schools SET timezone = 'UTC'");
            try {
                DB::transaction(function (): void {
                    $this->pdo()->exec('DELETE FROM school.org_schools');
                    throw new RuntimeException('savepoint fixture');
                });
            } catch (RuntimeException) {
            }
            $this->pdo()->exec('UPDATE school.org_schools SET is_active = false');
        });
        self::assertSame(['1', '2', '2'], array_column($this->markers(), 'cursor'));
        self::assertSame([1, 1, 2], array_column($this->markers(), 'ordinal'));
        self::assertSame(1, School::query()->count());
    }

    #[DataProvider('writerOutcomes')]
    public function test_concurrent_runtime_writers_cannot_overtake_a_pending_cursor(bool $commit): void
    {
        $a = School::factory()->create();
        $b = School::factory()->create();
        $observer = $this->observer();
        DB::beginTransaction();
        try {
            $this->pdo()->prepare('UPDATE school.org_schools SET is_active = false WHERE id = ?')->execute([$a->id]);
            $worker = $this->worker('UPDATE school.org_schools SET is_active = false WHERE id = ?', [$b->id]);
            $this->waiting($worker);
            self::assertSame('2', $observer->query('SELECT cursor::text FROM school.org_school_capture_epoch')->fetchColumn());
            self::assertSame(2, (int) $observer->query('SELECT count(*) FROM school.org_school_capture_changes')->fetchColumn());
            $commit ? DB::commit() : DB::rollBack();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        self::assertSame($commit ? '4' : '3', $this->finished($worker)['cursor']);
        self::assertSame($commit ? ['1', '2', '3', '4'] : ['1', '2', '3'], array_column($this->markers(), 'cursor'));
    }

    public static function writerOutcomes(): array
    {
        return ['commit' => [true], 'rollback' => [false]];
    }

    public function test_network_fk_delete_waits_for_counter_before_locking_parent_and_captures_child_update(): void
    {
        $network = SchoolNetwork::factory()->create();
        $school = School::factory()->create(['network_id' => $network->id]);
        DB::beginTransaction();
        try {
            $this->pdo()->prepare('UPDATE school.org_schools SET is_active = false WHERE id = ?')->execute([$school->id]);
            $worker = $this->worker('DELETE FROM school.org_school_networks WHERE id = ?', [$network->id]);
            $this->waiting($worker);
            // A missing BEFORE DELETE fence would already have locked/deleted the network row.
            $this->pdo()->prepare('SELECT id FROM school.org_school_networks WHERE id = ? FOR UPDATE NOWAIT')->execute([$network->id]);
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        self::assertSame('3', $this->finished($worker)['cursor']);
        self::assertNull(School::query()->findOrFail($school->id)->network_id);
        self::assertSame(['INSERT', 'UPDATE', 'UPDATE'], array_column($this->markers(), 'operation'));
        self::assertSame($school->id, $this->markers()[2]['after_school_id']);
    }

    public function test_runtime_blanket_crud_regrants_cannot_forge_or_disable_capture(): void
    {
        School::factory()->create();
        $cut = $this->capture()->capture();
        $markers = $this->markers();
        foreach ([
            'UPDATE school.org_school_capture_epoch SET cursor = cursor + 1',
            'UPDATE school.org_school_capture_epoch SET epoch = gen_random_uuid()',
            'UPDATE school.org_school_capture_epoch SET cursor = 0',
            'DELETE FROM school.org_school_capture_epoch',
            "INSERT INTO school.org_school_capture_epoch (singleton,epoch,cursor,last_ordinal) VALUES (true,gen_random_uuid(),0,0)",
            'TRUNCATE school.org_school_capture_epoch',
            'UPDATE school.org_school_capture_changes SET ordinal = ordinal + 1',
            'DELETE FROM school.org_school_capture_changes',
            'INSERT INTO school.org_school_capture_changes SELECT * FROM school.org_school_capture_changes',
            'TRUNCATE school.org_school_capture_changes', 'TRUNCATE school.org_schools CASCADE',
            'ALTER TABLE school.org_schools DISABLE TRIGGER ALL',
            'ALTER TABLE school.org_school_networks DISABLE TRIGGER ALL',
            'ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER ALL',
            'ALTER FUNCTION school.org_school_capture_begin() OWNER TO school_runtime',
            "SET session_replication_role = 'replica'", 'SET ROLE school_owner',
            'SELECT school.org_school_capture_begin()', 'SELECT school.org_school_capture_row()', 'SELECT school.org_school_capture_custody()',
        ] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
        }
        self::assertTrue($cut->equals($this->capture()->capture()));
        self::assertSame($markers, $this->markers());
        self::assertSame(7, (int) DB::selectOne("SELECT count(*) AS n FROM pg_trigger WHERE tgname LIKE 'org_school_capture_%' AND tgenabled = 'A'")->n);
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => DB::statement('TRUNCATE school.org_schools CASCADE'));
            self::fail('Administrative TRUNCATE silently discarded captured existence.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
        }
        OwnerRuntimeFixture::connect();
        self::assertTrue($cut->equals($this->capture()->capture()));
    }

    public function test_install_retains_unknown_baseline_and_rebinds_definers_while_used_downgrade_is_refused(): void
    {
        $old = $this->capture()->capture();
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_07_010000_create_school_registry_capture.php';
        DB::transaction(fn () => $migration->down());
        School::factory()->create(['onboarded_at' => '2020-01-01']);
        DB::transaction(fn () => $migration->up());
        OwnerRuntimeFixture::connect();
        self::assertNotSame($old->epoch, $this->capture()->capture()->epoch);
        self::assertSame('0', $this->capture()->capture()->cursor);
        self::assertSame([], $this->markers());
        self::assertSame(1, School::query()->count());
        $this->assertUnknown();
        $functions = DB::select(<<<'SQL'
SELECT p.proname, p.proowner = e.relowner AS same_owner, pg_has_role(current_user,e.relowner,'MEMBER') AS runtime_owns
FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
CROSS JOIN pg_class e
WHERE n.nspname = 'school' AND p.proname IN ('org_school_capture_begin','org_school_capture_row','org_school_capture_custody')
    AND e.oid = 'school.org_school_capture_epoch'::regclass
SQL);
        self::assertCount(3, $functions);
        foreach ($functions as $function) {
            self::assertTrue($function->same_owner);
            self::assertFalse($function->runtime_owns);
        }
        $this->pdo()->exec('DELETE FROM school.org_schools');
        self::assertSame('DELETE', $this->markers()[0]['operation']);
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            self::fail('Used capture custody was discarded.');
        } catch (LogicException $error) {
            self::assertStringContainsString('used School registry capture custody', $error->getMessage());
        }
        OwnerRuntimeFixture::connect();
        self::assertSame('1', $this->capture()->capture()->cursor);
        self::assertCount(1, $this->markers());
        $this->assertUnknown();
    }

    public function test_unregistered_triggers_and_cursor_exhaustion_fail_without_a_partial_marker(): void
    {
        $school = School::factory()->create();
        $cut = $this->capture()->capture();
        OwnerRuntimeFixture::restore();
        // Trusted administrator installs malicious registration fixtures; runtime cannot install triggers.
        DB::unprepared(<<<'SQL'
CREATE TABLE school.capture_begin_fixture (LIKE school.org_schools);
CREATE TABLE school.capture_row_fixture (LIKE school.org_schools);
CREATE TRIGGER bad_begin BEFORE INSERT ON school.capture_begin_fixture
    FOR EACH STATEMENT EXECUTE FUNCTION school.org_school_capture_begin();
CREATE TRIGGER bad_row AFTER INSERT ON school.capture_row_fixture
    FOR EACH ROW EXECUTE FUNCTION school.org_school_capture_row();
SQL);
        OwnerRuntimeFixture::connect();
        foreach (['begin', 'row'] as $kind) {
            $this->denied(function () use ($kind): void {
                $this->pdo()->exec("UPDATE school.org_schools SET timezone = 'UTC'");
                $this->pdo()->prepare('INSERT INTO school.capture_'.$kind.'_fixture (id,name) VALUES (?,?)')
                    ->execute([(string) Str::uuid7(), 'Unregistered fixture']);
            });
        }
        self::assertTrue($cut->equals($this->capture()->capture()));
        self::assertCount(1, $this->markers());
        OwnerRuntimeFixture::restore();
        // Explicit counter-exhaustion fixture, never a production reset/recovery operation.
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            DB::statement('UPDATE school.org_school_capture_epoch SET cursor = 18446744073709551615');
            DB::statement('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
        });
        OwnerRuntimeFixture::connect();
        $this->denied(fn () => $this->pdo()->prepare('DELETE FROM school.org_schools WHERE id = ?')->execute([$school->id]));
        self::assertSame('18446744073709551615', $this->capture()->capture()->cursor);
        self::assertSame(1, School::query()->count());
        self::assertCount(1, $this->markers());
        $this->assertUnknown();
    }

    private function assertUnknown(): void
    {
        $row = DB::selectOne('SELECT historical_baseline,source_coverage FROM school.org_school_capture_epoch');
        self::assertSame('unknown', $row->historical_baseline);
        self::assertSame('unknown', $row->source_coverage);
    }

    private function capture(): RegistryCapture
    {
        return new RegistryCapture;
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
        return $this->pdo()->query('SELECT epoch::text,cursor::text,ordinal,operation,before_school_id::text,after_school_id::text FROM school.org_school_capture_changes ORDER BY school.org_school_capture_changes.cursor,ordinal')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function denied(Closure $write): void
    {
        try {
            DB::transaction($write);
            self::fail('Runtime bypassed registry capture.');
        } catch (PDOException|QueryException $error) {
            self::assertNotEmpty($error->getCode());
        }
    }

    private function worker(string $sql, array $bindings): Process
    {
        $input = ['connection' => DB::connection()->getConfig(), 'sql' => $sql, 'bindings' => $bindings, 'slot' => 'second'];
        $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/registry-capture-worker.php'], getenv('EDUFY_TEST_APP'),
            ['EDUFY_REGISTRY_CAPTURE_WORKER' => json_encode($input, JSON_THROW_ON_ERROR)], timeout: 30);
        $worker->start();
        $this->processes[] = $worker;

        return $worker;
    }

    private function waiting(Process $worker): void
    {
        $deadline = microtime(true) + 15;
        do {
            $worker->checkTimeout();
            self::assertTrue($worker->isRunning(), $worker->getErrorOutput());
            DB::select('SELECT pg_stat_clear_snapshot()');
            if (DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND application_name = 'registry-capture-second' AND wait_event_type = 'Lock') AS waiting")->waiting) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Registry capture worker did not wait for the owning transaction.');
    }

    private function finished(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school_runtime', $result['login']);

        return $result;
    }
}
