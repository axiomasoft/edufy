<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Closure;
use Contingent\Contracts\EducationFormProcess;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\SchoolPolicy;
use Symfony\Component\Process\Process;

/** Explicit synthetic canonical accounts/school roles qualify local mechanics, never production report authority. */
final class EnrollmentCaptureOwnerTest extends ServiceTestCase
{
    private array $processes = [];

    private string $actor;

    private string $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        [$this->actor, $this->student] = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        SchoolPolicy::forEverySchool();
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

    #[DataProvider('grains')]
    public function test_runtime_bulk_upsert_cte_copy_identity_correction_delete_and_minimal_columns(string $table, string $dataset): void
    {
        [$school, , $class] = $this->structure();
        $before = $this->cut();
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        $schoolGrain = $dataset === 'school_enrollment';
        $columns = $schoolGrain ? 'id,student_id,school_id,enrolled_at,status,left_at' : 'id,student_id,school_id,enrolled_at,class_id,is_active,left_at';
        $row = fn (int $i): array => $schoolGrain
            ? [$ids[$i], $this->student, $school->id, '2026-09-01', 'left', '2026-09-02']
            : [$ids[$i], $this->student, $school->id, '2026-09-01', $class->id, 'false', '2026-09-02'];
        $slots = implode(',', array_fill(0, count($row(0)), '?'));
        $this->pdo()->prepare("INSERT INTO school.$table ($columns) VALUES ($slots),($slots)")->execute([...$row(0), ...$row(1)]);
        $this->pdo()->prepare("INSERT INTO school.$table ($columns) VALUES ($slots) ON CONFLICT (id) DO UPDATE SET enrolled_at = EXCLUDED.enrolled_at")->execute($row(0));
        $this->pdo()->prepare("WITH changed AS (UPDATE school.$table SET enrolled_at=enrolled_at WHERE id=? RETURNING id) SELECT id FROM changed")->execute([$ids[1]]);
        self::assertTrue($this->observer()->copyFromArray('school.'.$table, [implode("\t", $row(2))], "\t", '\N', $columns));
        $replacement = (string) Str::uuid7();
        $this->pdo()->prepare("UPDATE school.$table SET id=? WHERE id=?")->execute([$replacement, $ids[1]]);
        $this->pdo()->prepare("DELETE FROM school.$table WHERE id IN (?,?,?)")->execute([$ids[0], $replacement, $ids[2]]);
        self::assertSame((string) ((int) $before->cursor + 6), $this->cut()->cursor);
        $markers = $this->markers();
        self::assertCount(9, $markers);
        self::assertSame(['INSERT', 'INSERT', 'UPDATE', 'UPDATE', 'INSERT', 'UPDATE', 'DELETE', 'DELETE', 'DELETE'], array_column($markers, 'operation'));
        self::assertSame([1, 2, 1, 1, 1, 1, 1, 2, 3], array_column($markers, 'ordinal'));
        foreach ($markers as $marker) {
            self::assertSame($dataset, $marker['dataset']);
            self::assertSame(['epoch', 'cursor', 'ordinal', 'dataset', 'operation', 'before_school_id', 'after_school_id'], array_keys($marker));
            self::assertSame($marker['operation'] === 'INSERT' ? null : $school->id, $marker['before_school_id']);
            self::assertSame($marker['operation'] === 'DELETE' ? null : $school->id, $marker['after_school_id']);
        }
        foreach ([$this->student, $this->actor, $class->id, ...$ids, $replacement, '2026-09-01'] as $excluded) {
            self::assertStringNotContainsString($excluded, json_encode($markers, JSON_THROW_ON_ERROR));
        }
    }

    public static function grains(): array
    {
        return [['idt_school_enrollments', 'school_enrollment'], ['idt_student_enrollments', 'student_enrollment']];
    }

    #[DataProvider('grains')]
    public function test_pg16_merge_mixed_row_effects_share_one_cursor(string $table, string $dataset): void
    {
        [$school, , $class] = $this->structure();
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        $schoolGrain = $dataset === 'school_enrollment';
        $columns = $schoolGrain ? 'id,student_id,school_id,enrolled_at,status,left_at' : 'id,student_id,school_id,enrolled_at,class_id,is_active,left_at';
        $tail = $schoolGrain ? [$this->student, $school->id, '2026-09-01', 'left', '2026-09-02']
            : [$this->student, $school->id, '2026-09-01', $class->id, 'false', '2026-09-02'];
        $slots = implode(',', array_fill(0, count($tail), '?'));
        foreach (array_slice($ids, 0, 2) as $id) {
            $this->pdo()->prepare("INSERT INTO school.$table ($columns) VALUES (?,$slots)")->execute([$id, ...$tail]);
        }
        $before = $this->cut();
        $count = count($this->markers());
        $this->pdo()->prepare("MERGE INTO school.$table t USING (VALUES (?::uuid,'update'),(?::uuid,'delete'),(?::uuid,'insert')) incoming(id,action)
            ON t.id=incoming.id WHEN MATCHED AND incoming.action='delete' THEN DELETE
            WHEN MATCHED THEN UPDATE SET enrolled_at=t.enrolled_at
            WHEN NOT MATCHED THEN INSERT ($columns) VALUES (incoming.id,$slots)")->execute([...$ids, ...$tail]);
        $after = $this->cut();
        self::assertSame((string) ((int) $before->cursor + 1), $after->cursor);
        $markers = array_slice($this->markers(), $count);
        self::assertCount(3, $markers);
        $operations = array_column($markers, 'operation');
        sort($operations);
        self::assertSame(['DELETE', 'INSERT', 'UPDATE'], $operations);
        self::assertSame([1, 2, 3], array_column($markers, 'ordinal'));
        self::assertSame([$after->cursor], array_values(array_unique(array_column($markers, 'cursor'))));
        self::assertSame([$dataset], array_values(array_unique(array_column($markers, 'dataset'))));
    }

    public function test_owning_activation_and_form_change_capture_and_publication_failure_roll_back(): void
    {
        [$school, , $class] = $this->structure();
        $order = $this->tenant($school->id, function () use ($school): string {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $this->actor, 'position' => 'admin']);

            return EnrollmentOrder::factory()->create(['school_id' => $school->id, 'signed_by' => $this->actor])->id;
        });
        $before = $this->cut();
        $result = $this->tenant($school->id, fn () => app(EnrollmentService::class)->activate($this->student, $school->id, 'full_time', '2026-09-01', $this->actor, $class->id, $order));
        self::assertSame((string) ((int) $before->cursor + 1), $this->cut()->cursor);
        self::assertSame(['school_enrollment', 'student_enrollment'], array_column($this->markers(), 'dataset'));
        self::assertSame([1, 2], array_column($this->markers(), 'ordinal'));
        $this->tenant($school->id, fn () => app(EducationFormProcess::class)->fire('form.change', $result->enrollmentId, ['education_form' => 'distance'], $this->actor));
        self::assertSame('UPDATE', $this->markers()[2]['operation']);
        self::assertSame('school_enrollment', $this->markers()[2]['dataset']);
        $cut = $this->cut();
        $markers = $this->markers();
        $counts = $this->effectCounts();
        $bus = Mockery::mock(EventBus::class);
        $bus->shouldReceive('publish')->once()->andThrow(new RuntimeException('capture publication fixture'));
        app()->instance(EventBus::class, $bus);
        try {
            $this->tenant($school->id, fn () => app(EducationFormProcess::class)->fire('form.change', $result->enrollmentId, ['education_form' => 'full_time'], $this->actor));
            self::fail('Late publication failure committed a mutation.');
        } catch (RuntimeException $error) {
            self::assertSame('capture publication fixture', $error->getMessage());
        }
        self::assertTrue($cut->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        self::assertSame($counts, $this->effectCounts());
        self::assertSame('distance', $this->pdo()->query('SELECT education_form FROM school.idt_school_enrollments')->fetchColumn());
    }

    public function test_shared_registry_academic_and_both_enrollment_grains_use_one_cursor_and_global_ordinals(): void
    {
        [$school, $year, $class, $schoolEpisode, $classEpisode] = $this->episodes();
        $before = $this->cut();
        DB::transaction(function () use ($school, $year, $schoolEpisode, $classEpisode): void {
            $this->pdo()->prepare('UPDATE school.idt_school_enrollments SET education_form=? WHERE id=?')->execute(['distance', $schoolEpisode]);
            $this->pdo()->prepare('UPDATE school.org_schools SET timezone=? WHERE id=?')->execute(['UTC', $school->id]);
            $this->pdo()->prepare('UPDATE school.org_academic_years SET name=? WHERE id=?')->execute(['source correction', $year->id]);
            $this->pdo()->prepare('UPDATE school.idt_student_enrollments SET enrolled_at=enrolled_at WHERE id=?')->execute([$classEpisode]);
            try {
                $this->cut();
                self::fail('A provisional enrollment cut was disclosed.');
            } catch (LogicException $error) {
                self::assertStringContainsString('uncommitted', $error->getMessage());
            }
        });
        $after = $this->cut();
        self::assertSame($before->epoch, $after->epoch);
        self::assertSame((string) ((int) $before->cursor + 1), $after->cursor);
        $q = $this->pdo()->prepare('SELECT ordinal FROM school.org_school_capture_changes WHERE cursor=? UNION ALL SELECT ordinal FROM school.org_structure_capture_changes WHERE cursor=? UNION ALL SELECT ordinal FROM school.idt_enrollment_capture_changes WHERE cursor=? ORDER BY ordinal');
        $q->execute([$after->cursor, $after->cursor, $after->cursor]);
        self::assertSame([1, 2, 3, 4], $q->fetchAll(PDO::FETCH_COLUMN));
        [$other] = $this->structure();
        foreach (['idt_school_enrollments' => $schoolEpisode, 'idt_student_enrollments' => $classEpisode] as $table => $id) {
            $this->pdo()->prepare("UPDATE school.$table SET school_id=? WHERE id=?")->execute([$other->id, $id]);
            $marker = array_slice($this->markers(), -1)[0];
            self::assertSame($school->id, $marker['before_school_id']);
            self::assertSame($other->id, $marker['after_school_id']);
        }
    }

    public function test_rollback_savepoints_constraints_and_empty_statements_are_atomic(): void
    {
        [, , , $schoolEpisode, $classEpisode] = $this->episodes();
        $before = $this->cut();
        $markers = $this->markers();
        DB::beginTransaction();
        $this->pdo()->exec('UPDATE school.idt_school_enrollments SET enrolled_at=enrolled_at');
        $this->pdo()->exec('DELETE FROM school.idt_student_enrollments');
        DB::rollBack();
        self::assertTrue($before->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        foreach (["UPDATE school.idt_school_enrollments SET status='bad'", 'UPDATE school.idt_student_enrollments SET is_active=false',
            "UPDATE school.idt_school_enrollments SET student_id='01920000-0000-7000-8000-000000000099'",
            "UPDATE school.idt_student_enrollments SET class_id='01920000-0000-7000-8000-000000000099'"] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
            self::assertTrue($before->equals($this->cut()));
            self::assertSame($markers, $this->markers());
        }
        DB::transaction(function (): void {
            $this->pdo()->exec('UPDATE school.idt_school_enrollments SET enrolled_at=enrolled_at');
            try {
                DB::transaction(function (): void {
                    $this->pdo()->exec('DELETE FROM school.idt_student_enrollments');
                    throw new RuntimeException('savepoint fixture');
                });
            } catch (RuntimeException) {
            }
            $this->pdo()->exec('UPDATE school.idt_student_enrollments SET enrolled_at=enrolled_at');
        });
        self::assertSame([1, 2], array_column(array_slice($this->markers(), -2), 'ordinal'));
        $before = $this->cut();
        $count = count($this->markers());
        $this->pdo()->exec('UPDATE school.idt_school_enrollments SET enrolled_at=enrolled_at WHERE false');
        self::assertSame((string) ((int) $before->cursor + 1), $this->cut()->cursor);
        self::assertCount($count, $this->markers());
    }

    #[DataProvider('outcomes')]
    public function test_independent_registry_and_enrollment_writers_cannot_overtake_before_owning_rows(bool $commit, bool $registryFirst): void
    {
        [$school, , , $schoolEpisode] = $this->episodes();
        $before = $this->cut();
        $observer = $this->observer();
        DB::beginTransaction();
        try {
            $this->pdo()->exec($registryFirst ? 'UPDATE school.org_schools SET timezone=timezone' : 'UPDATE school.idt_school_enrollments SET enrolled_at=enrolled_at');
            $table = $registryFirst ? 'idt_school_enrollments' : 'org_schools';
            $id = $registryFirst ? $schoolEpisode : $school->id;
            $worker = $this->worker('pdo', "UPDATE school.$table SET id=id WHERE id=?", [$id]);
            $this->waiting($worker);
            self::assertSame($before->cursor, $observer->query('SELECT cursor::text FROM school.org_school_capture_epoch')->fetchColumn());
            $this->pdo()->prepare("SELECT id FROM school.$table WHERE id=? FOR UPDATE NOWAIT")->execute([$id]);
            $commit ? DB::commit() : DB::rollBack();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        self::assertSame((string) ((int) $before->cursor + ($commit ? 2 : 1)), $this->finished($worker)['cursor']);
    }

    public static function outcomes(): array
    {
        return [[true, true], [false, true], [true, false], [false, false]];
    }

    #[DataProvider('prelocks')]
    public function test_owner_prelocks_wait_on_counter_before_episode_or_pair_locks(string $kind): void
    {
        [$school, , , $schoolEpisode, $classEpisode] = $this->episodes();
        $sql = $kind === 'pair' ? 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))'
            : 'SELECT id FROM school.idt_'.$kind.'_enrollments WHERE id=? AND school_id=? FOR UPDATE';
        $bindings = $kind === 'pair' ? ['enrollment:'.$school->id.':'.$this->student]
            : [$kind === 'school' ? $schoolEpisode : $classEpisode, $school->id];
        $before = $this->cut();
        DB::beginTransaction();
        try {
            app(ReportingCapture::class)->lockBeforeMutation();
            $worker = $this->worker('prelock', $sql, $bindings, ['school' => $school->id, 'grain' => $kind]);
            $this->waiting($worker);
            if ($kind === 'pair') {
                $q = $this->pdo()->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?,0))');
                $q->execute($bindings);
                self::assertTrue($q->fetchColumn());
            } else {
                $this->pdo()->prepare($sql.' NOWAIT')->execute($bindings);
            }
        } finally {
            DB::rollBack();
        }
        self::assertSame($before->cursor, $this->finished($worker)['cursor']);
    }

    public static function prelocks(): array
    {
        return [['school'], ['student'], ['pair']];
    }

    public function test_real_form_fsm_waits_before_its_enrollment_subject_lock(): void
    {
        [$school, , , $schoolEpisode] = $this->episodes();
        $this->tenant($school->id, fn () => SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $this->actor, 'position' => 'admin']));
        $before = $this->cut();
        DB::beginTransaction();
        try {
            app(ReportingCapture::class)->lockBeforeMutation();
            $worker = $this->worker('fsm', '', [], ['school' => $school->id, 'enrollment' => $schoolEpisode, 'actor' => $this->actor]);
            $this->waiting($worker);
            $this->pdo()->prepare('SELECT id FROM school.idt_school_enrollments WHERE id=? FOR UPDATE NOWAIT')->execute([$schoolEpisode]);
        } finally {
            DB::rollBack();
        }
        self::assertSame((string) ((int) $before->cursor + 1), $this->finished($worker)['cursor']);
    }

    public function test_custody_and_cross_owner_port_deny_runtime_forgery_after_blanket_regrants(): void
    {
        $this->episodes();
        $before = $this->cut();
        $markers = $this->markers();
        self::assertSame(['epoch', 'cursor', 'ordinal', 'dataset', 'operation', 'before_school_id', 'after_school_id'],
            $this->pdo()->query("SELECT attname FROM pg_attribute WHERE attrelid='school.idt_enrollment_capture_changes'::regclass AND attnum>0 AND NOT attisdropped ORDER BY attnum")->fetchAll(PDO::FETCH_COLUMN));
        OwnerRuntimeFixture::restore();
        DB::statement('GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA school TO school_runtime');
        // The runtime has no TEMP/DDL grant. The administrator supplies an untrusted invoker
        // trigger fixture, without granting schema creation or ownership of any production relation.
        DB::unprepared(<<<'SQL'
CREATE TABLE school.enrollment_capture_spoof (n int);
CREATE FUNCTION school.enrollment_capture_spoof() RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER AS $$
BEGIN PERFORM school.org_reporting_capture_begin('school.idt_school_enrollments'); RETURN NEW; END $$;
CREATE TRIGGER spoof BEFORE INSERT ON school.enrollment_capture_spoof FOR EACH ROW EXECUTE FUNCTION school.enrollment_capture_spoof();
ALTER TABLE school.enrollment_capture_spoof OWNER TO school_runtime;
SQL);
        OwnerRuntimeFixture::connect();
        $routines = $this->pdo()->query("SELECT p.prosecdef,p.proconfig,p.proowner=e.relowner AS owner_matches,pg_has_role(current_user,e.relowner,'MEMBER') AS runtime_owns FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace CROSS JOIN pg_class e WHERE n.nspname='school' AND p.proname LIKE 'org_reporting_capture_%' AND e.oid='school.org_school_capture_epoch'::regclass")->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(4, $routines);
        foreach ($routines as $routine) {
            self::assertFalse($routine['prosecdef']);
            self::assertTrue($routine['owner_matches']);
            self::assertFalse($routine['runtime_owns']);
            self::assertStringContainsString('search_path=pg_catalog', $routine['proconfig']);
        }
        $this->denied(fn () => $this->pdo()->exec('CREATE TEMP TABLE enrollment_capture_temp_spoof (n int)'));
        $this->denied(fn () => $this->pdo()->exec('INSERT INTO school.enrollment_capture_spoof VALUES (1)'));
        foreach (["SELECT school.org_reporting_capture_assert('school.idt_school_enrollments')",
            "SELECT school.org_reporting_capture_begin('school.idt_school_enrollments')",
            "SELECT school.org_reporting_capture_next('school.idt_student_enrollments')",
            "SELECT school.org_reporting_capture_current('school.idt_school_enrollments')",
            'SELECT school.idt_enrollment_capture_begin()', 'SELECT school.idt_enrollment_capture_row()',
            'SELECT school.idt_enrollment_capture_custody()',
            'INSERT INTO school.idt_enrollment_capture_changes SELECT * FROM school.idt_enrollment_capture_changes',
            'UPDATE school.idt_enrollment_capture_changes SET ordinal=ordinal+1', 'DELETE FROM school.idt_enrollment_capture_changes',
            'UPDATE school.org_school_capture_epoch SET cursor=cursor+1', 'TRUNCATE school.idt_enrollment_capture_changes',
            'TRUNCATE school.idt_school_enrollments CASCADE', 'TRUNCATE school.idt_student_enrollments CASCADE',
            'ALTER TABLE school.idt_school_enrollments DISABLE TRIGGER ALL', 'ALTER TABLE school.idt_student_enrollments DISABLE TRIGGER ALL',
            'ALTER TABLE school.idt_enrollment_capture_changes DISABLE TRIGGER ALL',
            'ALTER FUNCTION school.idt_enrollment_capture_row() OWNER TO school_runtime',
            "SET session_replication_role='replica'", 'SET ROLE school_owner'] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
        }
        self::assertTrue($before->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        self::assertSame(6, (int) $this->pdo()->query("SELECT count(*) FROM pg_trigger WHERE tgname LIKE 'idt_enrollment_capture_%' AND tgenabled='A'")->fetchColumn());
        OwnerRuntimeFixture::restore();
        $this->denied(fn () => $this->pdo()->exec('TRUNCATE school.idt_student_enrollments CASCADE'));
        OwnerRuntimeFixture::connect();
    }

    public function test_installed_foreign_keys_are_restrictive_and_parent_delete_failure_rolls_back_capture(): void
    {
        [$school, , $class] = $this->episodes();
        $policies = $this->pdo()->query("SELECT conname,confdeltype,confupdtype FROM pg_constraint WHERE contype='f' AND conrelid IN ('school.idt_school_enrollments'::regclass,'school.idt_student_enrollments'::regclass) ORDER BY conname")->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(7, $policies); // school/class plus both grains' entry/exit orders.
        foreach ($policies as $policy) {
            self::assertContains($policy['confdeltype'], ['a', 'r']);
            self::assertContains($policy['confupdtype'], ['a', 'r']);
        }
        $before = $this->cut();
        $markers = $this->markers();
        foreach ([['org_schools', $school->id], ['org_classes', $class->id]] as [$table, $id]) {
            $this->denied(fn () => $this->pdo()->prepare("DELETE FROM school.$table WHERE id=?")->execute([$id]));
            self::assertTrue($before->equals($this->cut()));
            self::assertSame($markers, $this->markers());
        }
    }

    public function test_legacy_install_preserves_prefix_and_unknown_baseline_and_used_downgrade_is_refused(): void
    {
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_07_040000_create_enrollment_capture.php';
        $port = require dirname(__DIR__, 4).'/SchoolOrg/database/migrations/2026_11_07_030000_create_school_reporting_capture_port.php';
        try {
            DB::transaction(fn () => $port->down());
            self::fail('Installed Contingent registration lost its port.');
        } catch (LogicException $error) {
            self::assertStringContainsString('dependent enrollment', $error->getMessage());
        }
        DB::transaction(fn () => $migration->down());
        OwnerRuntimeFixture::connect();
        $this->episodes();
        $before = $this->cut();
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $migration->up());
        OwnerRuntimeFixture::connect();
        self::assertTrue($before->equals($this->cut()));
        self::assertSame([], $this->markers());
        self::assertSame(['unknown', 'unknown'], $this->pdo()->query('SELECT historical_baseline,source_coverage FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_NUM));
        $this->pdo()->exec('UPDATE school.idt_school_enrollments SET enrolled_at=enrolled_at');
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            self::fail('Used enrollment markers were removed.');
        } catch (LogicException $error) {
            self::assertStringContainsString('used Contingent enrollment', $error->getMessage());
        }
        OwnerRuntimeFixture::connect();
        self::assertCount(1, $this->markers());
    }

    public function test_invalid_registration_and_numeric_exhaustion_fail_atomically(): void
    {
        $this->episodes();
        $before = $this->cut();
        $markers = $this->markers();
        OwnerRuntimeFixture::restore();
        DB::unprepared(<<<'SQL'
CREATE TABLE school.enrollment_capture_bad_begin (LIKE school.idt_school_enrollments);
CREATE TRIGGER bad_begin BEFORE INSERT ON school.enrollment_capture_bad_begin FOR EACH STATEMENT EXECUTE FUNCTION school.idt_enrollment_capture_begin();
CREATE TABLE school.enrollment_capture_bad_row (LIKE school.idt_school_enrollments);
CREATE TRIGGER bad_row AFTER INSERT ON school.enrollment_capture_bad_row FOR EACH ROW EXECUTE FUNCTION school.idt_enrollment_capture_row();
SQL);
        OwnerRuntimeFixture::connect();
        foreach (['enrollment_capture_bad_begin', 'enrollment_capture_bad_row'] as $table) {
            $this->denied(fn () => $this->pdo()->exec("INSERT INTO school.$table SELECT * FROM school.idt_school_enrollments"));
        }
        self::assertTrue($before->equals($this->cut()));
        OwnerRuntimeFixture::restore();
        $this->denied(function (): void {
            $this->pdo()->exec('UPDATE school.idt_school_enrollments SET enrolled_at=enrolled_at');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.org_school_capture_epoch SET last_ordinal=9223372036854775807');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.idt_student_enrollments SET enrolled_at=enrolled_at');
        });
        self::assertTrue($before->equals($this->cut()));
        DB::transaction(function (): void {
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.org_school_capture_epoch SET cursor=18446744073709551615');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
        });
        OwnerRuntimeFixture::connect();
        foreach (['idt_school_enrollments', 'idt_student_enrollments'] as $table) {
            $this->denied(fn () => $this->pdo()->exec("UPDATE school.$table SET enrolled_at=enrolled_at"));
            self::assertSame('18446744073709551615', $this->cut()->cursor);
            self::assertSame($markers, $this->markers());
        }
    }

    public function test_public_lock_requires_a_transaction_and_does_not_fabricate_a_mutation(): void
    {
        $before = $this->cut();
        try {
            app(ReportingCapture::class)->lockBeforeMutation();
            self::fail('An autocommit lock was accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('active local transaction', $error->getMessage());
        }
        DB::transaction(fn () => app(ReportingCapture::class)->lockBeforeMutation());
        self::assertTrue($before->equals($this->cut()));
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

    private function episodes(): array
    {
        [$school, $year, $class] = $this->structure();
        $schoolEpisode = (string) Str::uuid7();
        $classEpisode = (string) Str::uuid7();
        $this->pdo()->prepare("INSERT INTO school.idt_school_enrollments (id,student_id,school_id,enrolled_at) VALUES (?,?,?,'2026-09-01')")->execute([$schoolEpisode, $this->student, $school->id]);
        $this->pdo()->prepare("INSERT INTO school.idt_student_enrollments (id,student_id,school_id,class_id,enrolled_at) VALUES (?,?,?,?,'2026-09-01')")->execute([$classEpisode, $this->student, $school->id, $class->id]);

        return [$school, $year, $class, $schoolEpisode, $classEpisode];
    }

    private function tenant(string $id, Closure $work): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $id), $work);
    }

    private function cut(): ReportingCaptureCut
    {
        return app(ReportingCapture::class)->capture();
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
        return $this->pdo()->query('SELECT epoch::text,cursor::text,ordinal,dataset,operation,before_school_id::text,after_school_id::text FROM school.idt_enrollment_capture_changes ORDER BY school.idt_enrollment_capture_changes.cursor,ordinal')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function effectCounts(): array
    {
        return $this->pdo()->query('SELECT (SELECT count(*) FROM school.carrier_audit),(SELECT count(*) FROM school.carrier_outbox)')->fetch(PDO::FETCH_NUM);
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

    private function worker(string $mode, string $sql, array $bindings, array $extra = []): Process
    {
        $input = ['connection' => DB::connection()->getConfig(), 'mode' => $mode, 'sql' => $sql, 'bindings' => $bindings, ...$extra];
        $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/enrollment-capture-worker.php'], getenv('EDUFY_TEST_APP'),
            ['EDUFY_ENROLLMENT_CAPTURE_WORKER' => json_encode($input, JSON_THROW_ON_ERROR)], timeout: 30);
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
            if (DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname=current_database() AND application_name='enrollment-capture-worker' AND wait_event_type='Lock') AS waiting")->waiting) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Enrollment writer did not wait on the shared counter.');
    }

    private function finished(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school_runtime', $result['login']);

        return $result;
    }
}
