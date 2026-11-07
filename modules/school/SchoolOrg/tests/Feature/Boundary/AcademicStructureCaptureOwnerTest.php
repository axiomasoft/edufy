<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Boundary;

use Closure;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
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
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\Building;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Domain\Registry\RegistryCapture;
use Symfony\Component\Process\Process;

/** Synthetic school/staff fixtures prove local mechanics only; no report, history or processing authority. */
final class AcademicStructureCaptureOwnerTest extends ServiceTestCase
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

    #[DataProvider('datasets')]
    public function test_raw_bulk_upsert_cte_copy_identity_change_and_delete_are_captured(string $table, string $dataset): void
    {
        [$school, $year] = $this->structure();
        $start = (int) $this->cut()->cursor;
        $before = count($this->markers());
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        $columns = $dataset === 'academic_year' ? 'id,school_id,name,starts_on,ends_on' : 'id,school_id,name,academic_year_id,grade';
        $row = fn (int $i): array => [$ids[$i], $school->id, 'fixture-'.$i,
            $dataset === 'academic_year' ? '2028-09-01' : $year->id, $dataset === 'academic_year' ? '2029-05-31' : 7];
        $this->pdo()->prepare("INSERT INTO school.$table ($columns) VALUES (?,?,?,?,?),(?,?,?,?,?)")
            ->execute([...$row(0), ...$row(1)]);
        $field = $dataset === 'academic_year' ? 'name' : 'grade';
        $this->pdo()->prepare("INSERT INTO school.$table ($columns) VALUES (?,?,?,?,?) ON CONFLICT (id) DO UPDATE SET $field = EXCLUDED.$field")->execute($row(0));
        $this->pdo()->prepare("WITH changed AS (UPDATE school.$table SET $field = $field WHERE id = ? RETURNING id) SELECT id FROM changed")->execute([$ids[1]]);
        self::assertTrue($this->observer()->copyFromArray('school.'.$table, [implode("\t", $row(2))], "\t", '\N', $columns));
        $replacement = (string) Str::uuid7();
        $this->pdo()->prepare("UPDATE school.$table SET id = ? WHERE id = ?")->execute([$replacement, $ids[1]]);
        $this->pdo()->prepare("DELETE FROM school.$table WHERE id IN (?,?,?)")->execute([$ids[0], $replacement, $ids[2]]);
        $markers = array_slice($this->markers(), $before);
        self::assertSame((string) ($start + 6), $this->cut()->cursor);
        self::assertCount(9, $markers);
        self::assertSame(['INSERT', 'INSERT', 'UPDATE', 'UPDATE', 'INSERT', 'UPDATE', 'DELETE', 'DELETE', 'DELETE'], array_column($markers, 'operation'));
        self::assertSame([1, 2, 1, 1, 1, 1, 1, 2, 3], array_column($markers, 'ordinal'));
        foreach ($markers as $marker) {
            self::assertSame($dataset, $marker['dataset']);
            self::assertSame(['epoch', 'cursor', 'ordinal', 'dataset', 'operation', 'before_school_id', 'after_school_id'], array_keys($marker));
            self::assertSame($marker['operation'] === 'INSERT' ? null : $school->id, $marker['before_school_id']);
            self::assertSame($marker['operation'] === 'DELETE' ? null : $school->id, $marker['after_school_id']);
        }
        // The invariant fails without both statement and row triggers; no values/identities are retained.
        self::assertStringNotContainsString('fixture-', json_encode($markers, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($ids[0], json_encode($markers, JSON_THROW_ON_ERROR));
    }

    public static function datasets(): array
    {
        return ['year' => ['org_academic_years', 'academic_year'], 'class' => ['org_classes', 'class']];
    }

    public function test_orm_and_query_builder_cover_every_accepted_source_field_and_school_moves(): void
    {
        [$school, $year, $class] = $this->structure();
        [$other, $otherYear] = $this->structure();
        $this->tenant($school->id, function () use ($year, $class): void {
            foreach (['name' => 'renamed-year', 'starts_on' => '2026-08-31', 'ends_on' => '2027-06-01'] as $field => $value) {
                $before = $this->cut();
                $year->update([$field => $value]);
                self::assertSame((string) ((int) $before->cursor + 1), $this->cut()->cursor);
                self::assertSame('academic_year', $this->markers()[array_key_last($this->markers())]['dataset']);
            }
            SchoolClass::query()->whereKey($class->id)->update(['grade' => null]);
            self::assertNull($class->fresh()->grade);
            SchoolClass::query()->whereKey($class->id)->update(['grade' => 9]);
        });
        $this->pdo()->prepare('UPDATE school.org_classes SET school_id = ?, academic_year_id = ? WHERE id = ?')->execute([$other->id, $otherYear->id, $class->id]);
        $this->pdo()->prepare('UPDATE school.org_academic_years SET school_id = ?, name = ? WHERE id = ?')->execute([$other->id, 'moved-year', $year->id]);
        foreach (array_slice($this->markers(), -2) as $marker) {
            self::assertSame($school->id, $marker['before_school_id']);
            self::assertSame($other->id, $marker['after_school_id']);
        }
        $this->tenant($other->id, fn () => SchoolClass::query()->whereKey($class->id)->delete());
        $this->tenant($other->id, fn () => AcademicYear::query()->whereKey($year->id)->delete());
        self::assertSame(['DELETE', 'DELETE'], array_column(array_slice($this->markers(), -2), 'operation'));
    }

    public function test_registry_year_and_class_share_one_cursor_and_global_ordinals_in_a_transaction(): void
    {
        [$school, $year, $class] = $this->structure();
        $before = $this->cut();
        $generation = DB::table('org_school_census_generation')->value('generation');
        DB::transaction(function () use ($school, $year, $class): void {
            $this->pdo()->prepare('UPDATE school.org_classes SET grade = 8 WHERE id = ?')->execute([$class->id]);
            $this->pdo()->prepare('UPDATE school.org_schools SET timezone = ? WHERE id = ?')->execute(['UTC', $school->id]);
            $this->pdo()->prepare('UPDATE school.org_academic_years SET name = ? WHERE id = ?')->execute(['new-year', $year->id]);
            try {
                $this->cut();
                self::fail('A provisional academic mutation was disclosed as a committed prefix.');
            } catch (LogicException $error) {
                self::assertStringContainsString('uncommitted', $error->getMessage());
            }
        });
        $after = $this->cut();
        self::assertSame($before->epoch, $after->epoch);
        self::assertSame((string) ((int) $before->cursor + 1), $after->cursor);
        $ordinals = $this->pdo()->query('SELECT ordinal FROM school.org_school_capture_changes WHERE cursor = '.$after->cursor.' UNION ALL SELECT ordinal FROM school.org_structure_capture_changes WHERE cursor = '.$after->cursor.' ORDER BY ordinal')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([1, 2, 3], $ordinals);
        self::assertNotSame($generation, DB::table('org_school_census_generation')->value('generation'));
    }

    public function test_rollback_savepoints_constraints_and_empty_statements_preserve_atomicity(): void
    {
        [$school, $year, $class] = $this->structure();
        $before = $this->cut();
        $markers = $this->markers();
        $generation = DB::table('org_school_census_generation')->value('generation');
        DB::beginTransaction();
        $this->pdo()->exec('UPDATE school.org_classes SET grade = 10');
        $this->pdo()->exec("UPDATE school.org_academic_years SET starts_on = '2026-08-31'");
        $this->pdo()->exec("UPDATE school.org_schools SET timezone = 'UTC'");
        DB::rollBack();
        self::assertTrue($before->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        self::assertSame($generation, DB::table('org_school_census_generation')->value('generation'));
        foreach (["UPDATE school.org_academic_years SET ends_on = starts_on", 'DELETE FROM school.org_academic_years',
            "UPDATE school.org_classes SET academic_year_id = '01920000-0000-7000-8000-000000000099'"] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
            self::assertTrue($before->equals($this->cut()));
            self::assertSame($markers, $this->markers());
        }
        DB::transaction(function (): void {
            $this->pdo()->exec('UPDATE school.org_classes SET grade = 8');
            try {
                DB::transaction(function (): void {
                    $this->pdo()->exec("UPDATE school.org_academic_years SET name = 'rolled-back'");
                    throw new RuntimeException('savepoint fixture');
                });
            } catch (RuntimeException) {
            }
            $this->pdo()->exec('UPDATE school.org_classes SET grade = 9');
        });
        self::assertSame([1, 2], array_column(array_slice($this->markers(), -2), 'ordinal'));
        $before = $this->cut();
        $count = count($this->markers());
        $this->pdo()->exec('UPDATE school.org_classes SET grade = grade WHERE false');
        self::assertSame((string) ((int) $before->cursor + 1), $this->cut()->cursor);
        self::assertCount($count, $this->markers());
    }

    #[DataProvider('writerOutcomes')]
    public function test_concurrent_structure_writer_waits_before_owning_rows_and_cannot_overtake(bool $commit, bool $registry): void
    {
        [$school, $year, $class] = $this->structure();
        $before = $this->cut();
        $observer = $this->observer();
        DB::beginTransaction();
        try {
            $this->pdo()->exec($registry ? "UPDATE school.org_schools SET timezone = 'UTC'" : "UPDATE school.org_academic_years SET name = 'pending'");
            $worker = $this->worker('UPDATE school.org_classes SET grade = 8 WHERE id = ?', [$class->id]);
            $this->waiting($worker);
            self::assertSame($before->cursor, $observer->query('SELECT cursor::text FROM school.org_school_capture_epoch')->fetchColumn());
            $this->pdo()->prepare('SELECT id FROM school.org_classes WHERE id = ? FOR UPDATE NOWAIT')->execute([$class->id]);
            $commit ? DB::commit() : DB::rollBack();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        self::assertSame((string) ((int) $before->cursor + ($commit ? 2 : 1)), $this->finished($worker)['cursor']);
    }

    public static function writerOutcomes(): array
    {
        return ['year commit' => [true, false], 'year rollback' => [false, false],
            'registry commit' => [true, true], 'registry rollback' => [false, true]];
    }

    public function test_excluded_columns_and_room_set_null_bypass_capture_but_staff_delete_uses_its_own_fence(): void
    {
        [$school, $year, $class] = $this->structure();
        // Explicit canonical fixture supplied by the owning harness; no foreign runtime application.
        $accounts = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        [$room, $staff] = $this->tenant($school->id, function () use ($school, $class, $accounts): array {
            $building = Building::factory()->create(['school_id' => $school->id]);
            $room = Room::factory()->create(['school_id' => $school->id, 'building_id' => $building->id]);
            $staff = SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $accounts[0]]);
            $class->update(['name' => 'non-source', 'is_active' => false, 'room_id' => $room->id, 'homeroom_staff_id' => $staff->id]);

            return [$room, $staff];
        });
        $before = $this->cut();
        $markers = $this->markers();
        $this->pdo()->exec('UPDATE school.org_academic_years SET is_current = true, updated_at = now()');
        self::assertTrue($before->equals($this->cut()));
        DB::beginTransaction();
        try {
            $this->pdo()->exec("UPDATE school.org_academic_years SET name = 'pending'");
            // The room FK still bypasses academic capture; staff now has independent owner capture.
            self::assertSame($before->cursor, $this->finished($this->worker('DELETE FROM school.org_rooms WHERE id = ?', [$room->id]))['cursor']);
            $worker = $this->worker('DELETE FROM school.idt_school_staff WHERE id = ?', [$staff->id]);
            $this->waiting($worker);
            $this->pdo()->prepare('SELECT id FROM school.idt_school_staff WHERE id = ? FOR UPDATE NOWAIT')->execute([$staff->id]);
        } finally {
            DB::rollBack();
        }
        self::assertSame((string) ((int) $before->cursor + 1), $this->finished($worker)['cursor']);
        $row = $this->pdo()->query('SELECT room_id,homeroom_staff_id FROM school.org_classes')->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['room_id' => null, 'homeroom_staff_id' => null], $row);
        self::assertSame((string) ((int) $before->cursor + 1), $this->cut()->cursor);
        self::assertSame($markers, $this->markers());
    }

    public function test_runtime_cannot_forge_rewrite_truncate_disable_or_invoke_capture_after_regrants(): void
    {
        $this->structure();
        self::assertSame(['epoch', 'cursor', 'ordinal', 'dataset', 'operation', 'before_school_id', 'after_school_id'],
            $this->pdo()->query("SELECT attname FROM pg_attribute WHERE attrelid = 'school.org_structure_capture_changes'::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum")->fetchAll(PDO::FETCH_COLUMN));
        $before = $this->cut();
        $markers = $this->markers();
        foreach (['INSERT INTO school.org_structure_capture_changes SELECT * FROM school.org_structure_capture_changes',
            'UPDATE school.org_structure_capture_changes SET ordinal = ordinal + 1', 'DELETE FROM school.org_structure_capture_changes',
            'TRUNCATE school.org_structure_capture_changes', 'TRUNCATE school.org_classes CASCADE', 'TRUNCATE school.org_academic_years CASCADE',
            'ALTER TABLE school.org_classes DISABLE TRIGGER ALL', 'ALTER TABLE school.org_academic_years DISABLE TRIGGER ALL',
            'ALTER TABLE school.org_structure_capture_changes DISABLE TRIGGER ALL',
            'ALTER FUNCTION school.org_structure_capture_row() OWNER TO school_runtime',
            'SELECT school.org_structure_capture_begin()', 'SELECT school.org_structure_capture_row()', 'SELECT school.org_structure_capture_custody()',
            "SET session_replication_role = 'replica'", 'SET ROLE school_owner'] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
        }
        self::assertTrue($before->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        self::assertSame(6, (int) DB::selectOne("SELECT count(*) AS n FROM pg_trigger WHERE tgname LIKE 'org_structure_capture_%' AND tgenabled = 'A'")->n);
        OwnerRuntimeFixture::restore();
        $this->denied(fn () => DB::statement('TRUNCATE school.org_classes CASCADE'));
        OwnerRuntimeFixture::connect();
        self::assertSame($markers, $this->markers());
    }

    public function test_extension_preserves_old_prefix_and_unknown_legacy_without_backfill_and_refuses_used_downgrade(): void
    {
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_07_020000_create_school_academic_structure_capture.php';
        DB::transaction(fn () => $migration->down());
        [$school, $year, $class] = $this->structure();
        $before = $this->cut();
        self::assertSame('1', $before->cursor); // Legacy structure did not have capture.
        DB::transaction(fn () => $migration->up());
        OwnerRuntimeFixture::connect();
        self::assertTrue($before->equals($this->cut()));
        self::assertSame([], $this->markers());
        self::assertSame(['unknown', 'unknown'], $this->pdo()->query('SELECT historical_baseline,source_coverage FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_NUM));
        $this->pdo()->exec('UPDATE school.org_classes SET grade = 9');
        self::assertSame('2', $this->cut()->cursor);
        $rows = $this->pdo()->query("SELECT p.proowner = e.relowner AS same_owner,pg_has_role(current_user,e.relowner,'MEMBER') AS runtime_owns FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace CROSS JOIN pg_class e WHERE n.nspname='school' AND p.proname LIKE 'org_structure_capture_%' AND e.oid='school.org_school_capture_epoch'::regclass")->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertTrue($row['same_owner']);
            self::assertFalse($row['runtime_owns']);
        }
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            self::fail('Used academic capture was discarded.');
        } catch (LogicException $error) {
            self::assertStringContainsString('used School academic capture custody', $error->getMessage());
        }
        OwnerRuntimeFixture::connect();
        self::assertCount(1, $this->markers());
    }

    public function test_unregistered_relations_and_numeric_exhaustion_fail_atomically(): void
    {
        $this->structure();
        $before = $this->cut();
        $markers = $this->markers();
        OwnerRuntimeFixture::restore();
        DB::unprepared(<<<'SQL'
CREATE TABLE school.academic_capture_fixture (LIKE school.org_academic_years);
CREATE TRIGGER bad_academic_begin BEFORE INSERT ON school.academic_capture_fixture
    FOR EACH STATEMENT EXECUTE FUNCTION school.org_structure_capture_begin();
CREATE TABLE school.academic_row_fixture (LIKE school.org_academic_years);
CREATE TRIGGER bad_academic_row AFTER INSERT ON school.academic_row_fixture
    FOR EACH ROW EXECUTE FUNCTION school.org_structure_capture_row();
SQL);
        OwnerRuntimeFixture::connect();
        foreach (['academic_capture_fixture', 'academic_row_fixture'] as $table) {
            $this->denied(function () use ($table): void {
                $this->pdo()->exec('UPDATE school.org_classes SET grade = 8');
                $this->pdo()->prepare("INSERT INTO school.$table SELECT * FROM school.org_academic_years")->execute();
            });
        }
        self::assertTrue($before->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        OwnerRuntimeFixture::restore();
        // A nested administrator-only overflow fixture rolls itself back; never a reset/recovery API.
        $this->denied(function (): void {
            $this->pdo()->exec('UPDATE school.org_classes SET grade = 8');
            DB::statement('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            DB::statement('UPDATE school.org_school_capture_epoch SET last_ordinal = 9223372036854775807');
            DB::statement('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec("UPDATE school.org_academic_years SET name = 'overflow'");
        });
        self::assertTrue($before->equals($this->cut()));
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            DB::statement('UPDATE school.org_school_capture_epoch SET cursor = 18446744073709551615');
            DB::statement('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
        });
        OwnerRuntimeFixture::connect();
        foreach (['UPDATE school.org_classes SET grade = 8', "UPDATE school.org_academic_years SET name = 'overflow'"] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
            self::assertSame('18446744073709551615', $this->cut()->cursor);
            self::assertSame($markers, $this->markers());
        }
    }

    private function structure(): array
    {
        $school = School::factory()->create();

        return $this->tenant($school->id, function () use ($school): array {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);

            return [$school, $year, $class];
        });
    }

    private function tenant(string $id, Closure $work): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $id), $work);
    }

    private function cut(): \SchoolOrg\Domain\Registry\RegistryCaptureCut
    {
        return (new RegistryCapture)->capture();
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
        return $this->pdo()->query('SELECT epoch::text,cursor::text,ordinal,dataset,operation,before_school_id::text,after_school_id::text FROM school.org_structure_capture_changes ORDER BY school.org_structure_capture_changes.cursor,ordinal')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function denied(Closure $write): void
    {
        try {
            DB::transaction($write);
            self::fail('Capture guard permitted an invalid mutation.');
        } catch (PDOException|QueryException $error) {
            self::assertNotEmpty($error->getCode());
        }
    }

    private function worker(string $sql, array $bindings): Process
    {
        $input = ['connection' => DB::connection()->getConfig(), 'sql' => $sql, 'bindings' => $bindings, 'slot' => 'academic'];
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
            if (DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname=current_database() AND application_name='registry-capture-academic' AND wait_event_type='Lock') AS waiting")->waiting) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Academic writer did not wait for the shared counter.');
    }

    private function finished(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school_runtime', $result['login']);

        return $result;
    }
}
