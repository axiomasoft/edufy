<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Closure;
use Contingent\Application\Ports\School\SchoolPermissionReader;
use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Contracts\SanctionGate;
use Contingent\Contracts\VettingProcess;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Contingent\Infrastructure\Moderation\PlatformBanStaffMembershipWriter;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\JournalServiceProvider;
use LogicException;
use Mockery;
use PDO;
use Pdo\Pgsql;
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
use Timetable\TimetableServiceProvider;

/** Synthetic accounts/reviewer policy prove local mechanics only, never production report authority. */
final class StaffCaptureOwnerTest extends ServiceTestCase
{
    private array $processes = [];

    private string $actor;

    private string $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(TimetableServiceProvider::class);
        $this->app->register(JournalServiceProvider::class);
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        [$this->actor, $this->user] = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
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

    public function test_bulk_upsert_cte_copy_id_correction_and_delete_keep_only_institution_metadata(): void
    {
        $schools = [School::factory()->create()->id, School::factory()->create()->id, School::factory()->create()->id];
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        $before = $this->cut();
        $columns = 'id,user_id,school_id,hired_at';
        $row = fn (int $n): array => [$ids[$n], $this->user, $schools[$n], '2026-09-01'];
        $this->pdo()->prepare("INSERT INTO school.idt_school_staff ($columns) VALUES (?,?,?,?),(?,?,?,?)")->execute([...$row(0), ...$row(1)]);
        $this->pdo()->prepare("INSERT INTO school.idt_school_staff ($columns) VALUES (?,?,?,?) ON CONFLICT(id) DO UPDATE SET hired_at=EXCLUDED.hired_at")->execute($row(0));
        $this->pdo()->prepare('WITH changed AS (UPDATE school.idt_school_staff SET education_level=? WHERE id=? RETURNING id) SELECT id FROM changed')->execute(['higher_other', $ids[1]]);
        self::assertTrue($this->observer()->copyFromArray('school.idt_school_staff', [implode("\t", $row(2))], "\t", '\N', $columns));
        $replacement = (string) Str::uuid7();
        $this->pdo()->prepare('UPDATE school.idt_school_staff SET id=? WHERE id=?')->execute([$replacement, $ids[1]]);
        $this->pdo()->prepare('DELETE FROM school.idt_school_staff WHERE id IN (?,?,?)')->execute([$ids[0], $replacement, $ids[2]]);
        self::assertSame((string) ((int) $before->cursor + 6), $this->cut()->cursor);
        $markers = $this->markers();
        self::assertCount(9, $markers);
        self::assertSame(['INSERT', 'INSERT', 'UPDATE', 'UPDATE', 'INSERT', 'UPDATE', 'DELETE', 'DELETE', 'DELETE'], array_column($markers, 'operation'));
        self::assertSame([1, 2, 1, 1, 1, 1, 1, 2, 3], array_column($markers, 'ordinal'));
        foreach ($markers as $marker) {
            self::assertSame(['epoch', 'cursor', 'ordinal', 'operation', 'before_school_id', 'after_school_id'], array_keys($marker));
            self::assertSame($marker['operation'] === 'INSERT' ? null : true, $marker['before_school_id'] === null ? null : in_array($marker['before_school_id'], $schools, true));
            self::assertSame($marker['operation'] === 'DELETE' ? null : true, $marker['after_school_id'] === null ? null : in_array($marker['after_school_id'], $schools, true));
        }
        foreach ([$this->user, $this->actor, ...$ids, $replacement, 'higher_other', '2026-09-01'] as $excluded) {
            self::assertStringNotContainsString($excluded, json_encode($markers, JSON_THROW_ON_ERROR));
        }
    }

    public function test_pg16_merge_captures_all_three_row_effects_under_one_cursor(): void
    {
        $schools = [School::factory()->create()->id, School::factory()->create()->id, School::factory()->create()->id];
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        for ($i = 0; $i < 2; $i++) {
            $this->pdo()->prepare('INSERT INTO school.idt_school_staff (id,user_id,school_id) VALUES (?,?,?)')->execute([$ids[$i], $this->user, $schools[$i]]);
        }
        $before = $this->cut();
        $this->pdo()->prepare("MERGE INTO school.idt_school_staff t USING (VALUES (?::uuid,?::uuid,'update'),(?::uuid,?::uuid,'delete'),(?::uuid,?::uuid,'insert')) s(id,school_id,action)
            ON t.id=s.id WHEN MATCHED AND s.action='delete' THEN DELETE WHEN MATCHED THEN UPDATE SET education_level='higher_other'
            WHEN NOT MATCHED THEN INSERT (id,user_id,school_id) VALUES (s.id,?::uuid,s.school_id)")->execute([$ids[0], $schools[0], $ids[1], $schools[1], $ids[2], $schools[2], $this->user]);
        $markers = array_slice($this->markers(), 2);
        $operations = array_column($markers, 'operation');
        sort($operations);
        self::assertSame(['DELETE', 'INSERT', 'UPDATE'], $operations);
        self::assertSame([1, 2, 3], array_column($markers, 'ordinal'));
        self::assertSame([(string) ((int) $before->cursor + 1)], array_values(array_unique(array_column($markers, 'cursor'))));
    }

    public function test_mutable_model_covers_reporting_fields_and_conservative_profile_updates_and_school_moves(): void
    {
        [$school, $staff] = $this->staff();
        $other = School::factory()->create();
        $this->tenant($school->id, function () use ($staff): void {
            foreach (['hired_at' => '2026-08-01', 'qualification_category' => 'first', 'category_assigned_on' => '2026-09-01',
                'education_level' => 'higher_pedagogical', 'position' => 'Teacher', 'teaching_started_on' => '2020-01-01',
                'weekly_load_hours' => '18.50', 'updated_at' => now()->addSecond()] as $field => $value) {
                $before = $this->cut();
                SchoolStaff::query()->whereKey($staff->id)->update([$field => $value]);
                self::assertSame((string) ((int) $before->cursor + 1), $this->cut()->cursor);
            }
        });
        $this->pdo()->prepare('UPDATE school.idt_school_staff SET school_id=? WHERE id=?')->execute([$other->id, $staff->id]);
        $marker = array_slice($this->markers(), -1)[0];
        self::assertSame($school->id, $marker['before_school_id']);
        self::assertSame($other->id, $marker['after_school_id']);
    }

    public function test_shared_registry_academic_enrollment_and_staff_prefix_and_atomic_rollback(): void
    {
        [$school, $staff] = $this->staff();
        [$year, $class] = $this->tenant($school->id, function () use ($school): array {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);

            return [$year, SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id])];
        });
        $before = $this->cut();
        $write = function () use ($school, $staff, $year, $class): void {
            $this->pdo()->prepare('UPDATE school.idt_school_staff SET hired_at=hired_at WHERE id=?')->execute([$staff->id]);
            $this->pdo()->prepare('UPDATE school.org_schools SET timezone=timezone WHERE id=?')->execute([$school->id]);
            $this->pdo()->prepare('UPDATE school.org_academic_years SET name=name WHERE id=?')->execute([$year->id]);
            $this->pdo()->prepare("INSERT INTO school.idt_school_enrollments(id,student_id,school_id,enrolled_at) VALUES (?,?,?,'2026-09-01')")->execute([(string) Str::uuid7(), $this->user, $school->id]);
            $this->pdo()->prepare("INSERT INTO school.idt_student_enrollments(id,student_id,school_id,class_id,enrolled_at) VALUES (?,?,?,?,'2026-09-01')")->execute([(string) Str::uuid7(), $this->user, $school->id, $class->id]);
        };
        $markers = $this->markers();
        DB::beginTransaction();
        $write();
        try {
            $this->cut();
            self::fail('A provisional staff cut was disclosed.');
        } catch (LogicException $error) {
            self::assertStringContainsString('uncommitted', $error->getMessage());
        }
        DB::rollBack();
        self::assertTrue($before->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        DB::transaction($write);
        $cut = $this->cut();
        self::assertSame($before->epoch, $cut->epoch);
        self::assertSame((string) ((int) $before->cursor + 1), $cut->cursor);
        $q = $this->pdo()->prepare('SELECT ordinal FROM school.org_school_capture_changes WHERE cursor=? UNION ALL SELECT ordinal FROM school.org_structure_capture_changes WHERE cursor=? UNION ALL SELECT ordinal FROM school.idt_enrollment_capture_changes WHERE cursor=? UNION ALL SELECT ordinal FROM school.idt_staff_capture_changes WHERE cursor=? ORDER BY ordinal');
        $q->execute(array_fill(0, 4, $cut->cursor));
        self::assertSame([1, 2, 3, 4, 5], $q->fetchAll(PDO::FETCH_COLUMN));
        DB::transaction(function (): void {
            $this->pdo()->exec('UPDATE school.idt_school_staff SET education_level=education_level');
            try {
                DB::transaction(function (): void {
                    $this->pdo()->exec('DELETE FROM school.idt_school_staff');
                    throw new RuntimeException('staff savepoint');
                });
            } catch (RuntimeException) {
            }
            $this->pdo()->exec('UPDATE school.idt_school_staff SET education_level=education_level');
        });
        self::assertSame([1, 2], array_column(array_slice($this->markers(), -2), 'ordinal'));
    }

    public function test_real_vetting_submit_approve_reject_and_late_event_failure_preserve_atomicity(): void
    {
        $school = School::factory()->create();
        $this->reviewer();
        $this->tenant($school->id, function () use ($school): void {
            $vetting = app(VettingProcess::class);
            $id = $vetting->submit(['school_id' => $school->id, 'user_id' => $this->user], $this->user);
            self::assertSame('INSERT', $this->markers()[0]['operation']);
            $vetting->fire('vetting.start_prescreen', $id, [], null);
            $vetting->fire('vetting.prescreen_allow', $id, ['verdict' => 'allow'], null);
            $cut = $this->cut();
            $markers = $this->markers();
            $counts = $this->pdo()->query('SELECT (SELECT count(*) FROM school.carrier_audit),(SELECT count(*) FROM school.carrier_outbox)')->fetch(PDO::FETCH_NUM);
            $original = app(EventBus::class);
            $bus = Mockery::mock(EventBus::class);
            $bus->shouldReceive('publish')->once()->andThrow(new RuntimeException('staff publication fixture'));
            app()->instance(EventBus::class, $bus);
            try {
                $vetting->fire('vetting.approve', $id, [], $this->actor);
                self::fail('Failed staff publication committed.');
            } catch (RuntimeException $error) {
                self::assertSame('staff publication fixture', $error->getMessage());
            }
            self::assertTrue($cut->equals($this->cut()));
            self::assertSame($markers, $this->markers());
            self::assertSame($counts, $this->pdo()->query('SELECT (SELECT count(*) FROM school.carrier_audit),(SELECT count(*) FROM school.carrier_outbox)')->fetch(PDO::FETCH_NUM));
            self::assertFalse(SchoolStaff::query()->where('user_id', $this->user)->sole()->is_active);
            app()->instance(EventBus::class, $original);
            // The handler is readonly and retains its bus: rebuild it after the explicit failure fixture.
            app(VettingProcess::class)->fire('vetting.approve', $id, [], $this->actor);
            self::assertTrue(SchoolStaff::query()->where('user_id', $this->user)->sole()->is_active);
            // Synthetic sanctions answer only admits this local writer test; no live Moderation qualification.
            app()->instance(SanctionGate::class, new class implements SanctionGate
            {
                public function permitsFastTrack(string $userId): bool
                {
                    return true;
                }
            });
            $other = School::factory()->create();
            $this->tenant($other->id, fn () => app(VettingProcess::class)->fastTrack(['school_id' => $other->id, 'user_id' => $this->user], $this->user));
            $next = app(VettingProcess::class)->submit(['school_id' => $school->id, 'user_id' => $this->user], $this->user);
            self::assertFalse(SchoolStaff::query()->where('user_id', $this->user)->sole()->is_active);
            app(VettingProcess::class)->fire('vetting.start_prescreen', $next, [], null);
            app(VettingProcess::class)->fire('vetting.prescreen_allow', $next, ['verdict' => 'allow'], null);
            app(VettingProcess::class)->fire('vetting.reject', $next, [], $this->actor);
            self::assertSame(['INSERT', 'UPDATE', 'INSERT', 'UPDATE', 'UPDATE'], array_column($this->markers(), 'operation'));
        });
    }

    public function test_bound_membership_writers_and_event_provenance_mode_capture_without_policy_changes(): void
    {
        [$school, $staff] = $this->staff();
        [$other, $otherStaff] = $this->staff();
        $writer = app(PlatformBanStaffMembership::class);
        $this->tenant($school->id, fn () => $writer->deactivateForSchool($this->user, $school->id));
        self::assertSame(1, $this->tenant($school->id, fn () => $writer->restoreForSchool($this->user, $school->id)));
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $writer->deactivateAllForUser($this->user));
        self::assertSame(2, app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $writer->restoreAllForUser($this->user)));
        $eventWriter = new PlatformBanStaffMembershipWriter(sanctionEvents: true);
        $this->tenant($school->id, fn () => $eventWriter->deactivateForSchool($this->user, $school->id));
        $token = $this->pdo()->query("SELECT sanction_restore_token FROM school.idt_school_staff WHERE id='{$staff->id}'")->fetchColumn();
        self::assertNotNull($token);
        $this->tenant($school->id, fn () => SchoolStaff::query()->whereKey($staff->id)->update(['education_level' => 'higher_other']));
        self::assertSame($token, $this->pdo()->query("SELECT sanction_restore_token FROM school.idt_school_staff WHERE id='{$staff->id}'")->fetchColumn());
        self::assertSame(1, $this->tenant($school->id, fn () => $eventWriter->restoreForSchool($this->user, $school->id)));
        self::assertCount(11, $this->markers());
        self::assertTrue($this->tenant($other->id, fn () => $otherStaff->fresh()->is_active));
    }

    public function test_real_staff_delete_set_null_is_staff_invalidation_without_academic_marker(): void
    {
        [$school, $staff] = $this->staff();
        $class = $this->tenant($school->id, function () use ($school, $staff): SchoolClass {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);

            return SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'homeroom_staff_id' => $staff->id]);
        });
        $count = $this->pdo()->query('SELECT count(*) FROM school.org_structure_capture_changes')->fetchColumn();
        $before = $this->cut();
        $this->pdo()->prepare('DELETE FROM school.idt_school_staff WHERE id=?')->execute([$staff->id]);
        self::assertSame((string) ((int) $before->cursor + 1), $this->cut()->cursor);
        self::assertNull($this->tenant($school->id, fn () => $class->fresh()->homeroom_staff_id));
        self::assertSame($count, $this->pdo()->query('SELECT count(*) FROM school.org_structure_capture_changes')->fetchColumn());
        self::assertSame('DELETE', $this->markers()[1]['operation']);
    }

    public function test_constraint_canonical_reference_restrictive_deletes_and_empty_statements(): void
    {
        [$school, $staff] = $this->staff();
        $this->tenant($school->id, fn () => StaffVerification::query()->create(['school_id' => $school->id, 'school_staff_id' => $staff->id]));
        $before = $this->cut();
        $markers = $this->markers();
        foreach (["UPDATE school.idt_school_staff SET education_level='invalid'", "UPDATE school.idt_school_staff SET qualification_category=NULL,category_assigned_on='2026-01-01'",
            'UPDATE school.idt_school_staff SET is_active=false', "UPDATE school.idt_school_staff SET user_id='01920000-0000-7000-8000-000000000099'",
            'DELETE FROM school.idt_school_staff', 'DELETE FROM school.org_schools'] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
            self::assertTrue($before->equals($this->cut()));
            self::assertSame($markers, $this->markers());
        }
        $this->pdo()->exec('UPDATE school.idt_school_staff SET hired_at=hired_at WHERE false');
        self::assertSame((string) ((int) $before->cursor + 1), $this->cut()->cursor);
        self::assertSame($markers, $this->markers());
        $policies = $this->pdo()->query("SELECT conrelid::regclass::text AS relation,confdeltype,confupdtype FROM pg_constraint WHERE contype='f' AND (conrelid='school.idt_school_staff'::regclass OR confrelid='school.idt_school_staff'::regclass)")->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(3, $policies);
        self::assertCount(1, array_filter($policies, fn (array $p): bool => $p['confdeltype'] === 'n'));
        foreach ($policies as $policy) {
            self::assertContains($policy['confupdtype'], ['a', 'r']);
        }
    }

    #[DataProvider('outcomes')]
    public function test_independent_staff_and_registry_writers_cannot_overtake(bool $commit, bool $staffFirst): void
    {
        [$school, $staff] = $this->staff();
        $before = $this->cut();
        DB::beginTransaction();
        try {
            $this->pdo()->exec($staffFirst ? 'UPDATE school.idt_school_staff SET hired_at=hired_at' : 'UPDATE school.org_schools SET timezone=timezone');
            $table = $staffFirst ? 'org_schools' : 'idt_school_staff';
            $id = $staffFirst ? $school->id : $staff->id;
            $worker = $this->worker('pdo', "UPDATE school.$table SET id=id WHERE id=?", [$id]);
            $this->waiting($worker);
            self::assertSame($before->cursor, $this->observer()->query('SELECT cursor::text FROM school.org_school_capture_epoch')->fetchColumn());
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
    public function test_staff_vetting_and_projection_prelocks_take_counter_first(string $kind): void
    {
        [$school, $staff] = $this->staff();
        $verification = $this->tenant($school->id, fn () => StaffVerification::query()->create(['school_id' => $school->id, 'school_staff_id' => $staff->id]));
        $row = $kind === 'staff' ? $staff->id : $verification->id;
        $key = $kind === 'projection' ? 'contingent.sanction_projection' : 'contingent.staff_sanctions:'.$this->user;
        DB::beginTransaction();
        try {
            app(ReportingCapture::class)->lockBeforeMutation();
            $worker = $this->worker('prelock', '', [], ['kind' => $kind, 'row' => $row, 'school' => $school->id, 'key' => $key, 'actor' => $this->user]);
            $this->waiting($worker);
            if (in_array($kind, ['staff', 'verification', 'fsm'], true)) {
                $table = $kind === 'staff' ? 'idt_school_staff' : 'idt_staff_verifications';
                $this->pdo()->prepare("SELECT id FROM school.$table WHERE id=? FOR UPDATE NOWAIT")->execute([$row]);
            } else {
                $q = $this->pdo()->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?,0))');
                $q->execute([$key]);
                self::assertTrue($q->fetchColumn());
            }
        } finally {
            DB::rollBack();
        }
        self::assertSame($this->cut()->cursor, $this->finished($worker)['cursor']);
    }

    public static function prelocks(): array
    {
        return [['staff'], ['verification'], ['projection'], ['user'], ['fsm']];
    }

    public function test_custody_and_invoker_registration_survive_blanket_regrants_and_forged_triggers(): void
    {
        $this->staff();
        $before = $this->cut();
        $markers = $this->markers();
        self::assertSame(['epoch', 'cursor', 'ordinal', 'operation', 'before_school_id', 'after_school_id'], $this->pdo()->query("SELECT attname FROM pg_attribute WHERE attrelid='school.idt_staff_capture_changes'::regclass AND attnum>0 AND NOT attisdropped ORDER BY attnum")->fetchAll(PDO::FETCH_COLUMN));
        OwnerRuntimeFixture::restore();
        DB::statement('GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA school TO school_runtime');
        DB::unprepared(<<<'SQL'
CREATE TABLE school.staff_capture_spoof(n int);
CREATE FUNCTION school.staff_capture_spoof() RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER AS $$
BEGIN PERFORM school.org_reporting_capture_begin('school.idt_school_staff'); RETURN NEW; END $$;
CREATE TRIGGER spoof BEFORE INSERT ON school.staff_capture_spoof FOR EACH ROW EXECUTE FUNCTION school.staff_capture_spoof();
ALTER TABLE school.staff_capture_spoof OWNER TO school_runtime;
CREATE TABLE school.staff_capture_bad (LIKE school.idt_school_staff);
CREATE TRIGGER bad BEFORE INSERT ON school.staff_capture_bad FOR EACH STATEMENT EXECUTE FUNCTION school.idt_staff_capture_begin();
SQL);
        OwnerRuntimeFixture::connect();
        foreach (['INSERT INTO school.staff_capture_spoof VALUES (1)', 'INSERT INTO school.staff_capture_bad SELECT * FROM school.idt_school_staff',
            "SELECT school.org_reporting_capture_assert('school.idt_school_staff')", "SELECT school.org_reporting_capture_begin('school.idt_school_staff')",
            "SELECT school.org_reporting_capture_next('school.idt_school_staff')", "SELECT school.org_reporting_capture_current('school.idt_school_staff')",
            'SELECT school.idt_staff_capture_begin()', 'SELECT school.idt_staff_capture_row()', 'SELECT school.idt_staff_capture_custody()',
            'INSERT INTO school.idt_staff_capture_changes SELECT * FROM school.idt_staff_capture_changes', 'UPDATE school.idt_staff_capture_changes SET ordinal=ordinal+1',
            'DELETE FROM school.idt_staff_capture_changes', 'TRUNCATE school.idt_staff_capture_changes', 'TRUNCATE school.idt_school_staff CASCADE',
            'UPDATE school.org_school_capture_epoch SET cursor=cursor+1', 'ALTER TABLE school.idt_school_staff DISABLE TRIGGER ALL',
            'ALTER TABLE school.idt_staff_capture_changes DISABLE TRIGGER ALL', 'ALTER FUNCTION school.idt_staff_capture_row() OWNER TO school_runtime',
            "SET session_replication_role='replica'", 'SET ROLE school_owner'] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
        }
        self::assertTrue($before->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        self::assertSame(4, (int) $this->pdo()->query("SELECT count(*) FROM pg_trigger WHERE tgname LIKE 'idt_staff_capture_%' AND tgenabled='A'")->fetchColumn());
        self::assertSame(4, (int) $this->pdo()->query("SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='school' AND p.proname LIKE 'org_reporting_capture_%' AND NOT p.prosecdef")->fetchColumn());
        OwnerRuntimeFixture::restore();
        $this->denied(fn () => $this->pdo()->exec('TRUNCATE school.idt_school_staff CASCADE'));
        OwnerRuntimeFixture::connect();
    }

    public function test_legacy_install_preserves_epoch_unknown_baseline_and_refuses_used_downgrade(): void
    {
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_07_060000_create_staff_capture.php';
        $registration = require dirname(__DIR__, 4).'/SchoolOrg/database/migrations/2026_11_07_050000_register_contingent_staff_reporting_capture.php';
        try {
            DB::transaction(fn () => $registration->down());
            self::fail('Installed staff capture lost its registration.');
        } catch (LogicException $error) {
            self::assertStringContainsString('dependent staff', $error->getMessage());
        }
        DB::transaction(fn () => $migration->down());
        DB::transaction(fn () => $registration->down());
        // The later Journal participant survives removal of the older staff registration.
        $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value WHERE false');
        $this->pdo()->exec('UPDATE school.jrn_gia_results SET updated_at=updated_at WHERE false');
        // Restore carries fixture_admin's config name; ORM must retain the runtime connection name.
        config()->set('database.connections.pgsql.name', 'pgsql');
        OwnerRuntimeFixture::connect();
        $this->staff();
        $before = $this->cut();
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $registration->up());
        DB::transaction(fn () => $migration->up());
        OwnerRuntimeFixture::connect();
        self::assertTrue($before->equals($this->cut()));
        self::assertSame([], $this->markers());
        // Reapplying the legacy allowlist must preserve Journal as well.
        $this->pdo()->exec('UPDATE school.jrn_attendance SET date=date WHERE false');
        $this->pdo()->exec('UPDATE school.jrn_gia_admissions SET updated_at=updated_at WHERE false');
        self::assertSame(['unknown', 'unknown'], $this->pdo()->query('SELECT historical_baseline,source_coverage FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_NUM));
        $this->pdo()->exec('UPDATE school.idt_school_staff SET hired_at=hired_at');
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            self::fail('Used staff custody was removed.');
        } catch (LogicException $error) {
            self::assertStringContainsString('used Contingent staff', $error->getMessage());
        }
        OwnerRuntimeFixture::connect();
    }

    public function test_missing_custody_and_cursor_or_ordinal_exhaustion_fail_atomically(): void
    {
        $this->staff();
        $before = $this->cut();
        $markers = $this->markers();
        OwnerRuntimeFixture::restore();
        $this->denied(function (): void {
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('DELETE FROM school.org_school_capture_epoch');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.idt_school_staff SET hired_at=hired_at');
        });
        self::assertTrue($before->equals($this->cut()));
        $this->denied(function (): void {
            $this->pdo()->exec('UPDATE school.idt_school_staff SET hired_at=hired_at');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.org_school_capture_epoch SET last_ordinal=9223372036854775807');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.idt_school_staff SET hired_at=hired_at');
        });
        self::assertTrue($before->equals($this->cut()));
        DB::transaction(function (): void {
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.org_school_capture_epoch SET cursor=18446744073709551615');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
        });
        OwnerRuntimeFixture::connect();
        $this->denied(fn () => $this->pdo()->exec('UPDATE school.idt_school_staff SET hired_at=hired_at'));
        self::assertSame('18446744073709551615', $this->cut()->cursor);
        self::assertSame($markers, $this->markers());
    }

    private function reviewer(): void
    {
        $actor = $this->actor;
        app()->instance(SchoolPermissionReader::class, new class($actor) implements SchoolPermissionReader
        {
            public function __construct(private string $actor) {}

            public function roleFor(string $actorId, string $permission): ?string
            {
                return $actorId === $this->actor ? 'synthetic-reviewer' : null;
            }

            public function actorIdsFor(string $permission): array
            {
                return [$this->actor];
            }
        });
    }

    private function staff(): array
    {
        $school = School::factory()->create();

        return [$school, $this->tenant($school->id, fn () => SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $this->user, 'hired_at' => '2026-09-01']))];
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

    private function observer(): Pgsql
    {
        $c = DB::connection()->getConfig();

        return Pgsql::connect("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function markers(): array
    {
        return $this->pdo()->query('SELECT epoch::text,cursor::text,ordinal,operation,before_school_id::text,after_school_id::text FROM school.idt_staff_capture_changes ORDER BY school.idt_staff_capture_changes.cursor,ordinal')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function denied(Closure $write): void
    {
        try {
            DB::transaction($write);
            self::fail('Staff capture permitted an invalid mutation.');
        } catch (PDOException|QueryException $error) {
            self::assertNotEmpty($error->getCode());
        }
    }

    private function worker(string $mode, string $sql, array $bindings, array $extra = []): Process
    {
        $input = ['connection' => DB::connection()->getConfig(), 'mode' => $mode, 'sql' => $sql, 'bindings' => $bindings, ...$extra];
        $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/staff-capture-worker.php'], getenv('EDUFY_TEST_APP'),
            ['EDUFY_STAFF_CAPTURE_WORKER' => json_encode($input, JSON_THROW_ON_ERROR)], timeout: 30);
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
            if (DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname=current_database() AND application_name='staff-capture-worker' AND wait_event_type='Lock') AS waiting")->waiting) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Staff writer did not wait on the shared counter.');
    }

    private function finished(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school_runtime', $result['login']);

        return $result;
    }
}
