<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Analytics\AnalyticsServiceProvider;
use Analytics\Contracts\GovernmentSchoolFacts;
use Closure;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Infrastructure\Erasure\ContingentRetainHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\JournalServiceProvider;
use LogicException;
use PDO;
use Pdo\Pgsql;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\SchoolPolicy;
use Symfony\Component\Process\Process;
use Timetable\TimetableServiceProvider;

/** Explicit synthetic canonical accounts/policy qualify local SQL only, never report authority. */
final class EducationDocumentCaptureOwnerTest extends ServiceTestCase
{
    private array $processes = [];

    private string $actor;

    private string $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(TimetableServiceProvider::class);
        $this->app->register(JournalServiceProvider::class);
        $this->app->register(AnalyticsServiceProvider::class);
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        [$this->actor, $this->user] = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        SchoolPolicy::forEverySchool();
        self::assertSame('school_runtime', $this->pdo()->query('SELECT session_user')->fetchColumn());
        $version = (int) $this->pdo()->query('SHOW server_version_num')->fetchColumn();
        self::assertSame(19, intdiv($version, 10000));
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

    public function test_bulk_upsert_cte_copy_identity_correction_and_delete_keep_only_institutions(): void
    {
        [$school, $first, $year] = $this->document();
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        $columns = 'id,school_id,student_id,academic_year_id,level,blank_number,registry_no,issued_on,issued_by';
        $row = fn (int $n): array => [$ids[$n], $school->id, $this->user, $year->id, 'basic_general', 'PRIVATE-BLANK-'.$n, 20000 + $n, '2026-06-20', $this->actor];
        $before = $this->cut();
        $this->pdo()->prepare("INSERT INTO school.idt_education_documents ($columns) VALUES (?,?,?,?,?,?,?,?,?),(?,?,?,?,?,?,?,?,?)")->execute([...$row(0), ...$row(1)]);
        $this->pdo()->prepare("INSERT INTO school.idt_education_documents ($columns) VALUES (?,?,?,?,?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET issued_on=EXCLUDED.issued_on")->execute($row(0));
        $this->pdo()->prepare('WITH changed AS (UPDATE school.idt_education_documents SET with_honors=true WHERE id=? RETURNING id) SELECT id FROM changed')->execute([$ids[1]]);
        self::assertTrue($this->observer()->copyFromArray('school.idt_education_documents', [implode("\t", $row(2))], "\t", '\N', $columns));
        $replacement = (string) Str::uuid7();
        $this->pdo()->prepare('UPDATE school.idt_education_documents SET id=? WHERE id=?')->execute([$replacement, $ids[1]]);
        $this->pdo()->prepare('DELETE FROM school.idt_education_documents WHERE id IN (?,?,?)')->execute([$ids[0], $replacement, $ids[2]]);
        self::assertSame((string) ((int) $before->cursor + 6), $this->cut()->cursor);
        $markers = array_slice($this->markers(), 1);
        self::assertCount(9, $markers);
        self::assertSame(['INSERT', 'INSERT', 'UPDATE', 'UPDATE', 'INSERT', 'UPDATE', 'DELETE', 'DELETE', 'DELETE'], array_column($markers, 'operation'));
        self::assertSame([1, 2, 1, 1, 1, 1, 1, 2, 3], array_column($markers, 'ordinal'));
        foreach ($markers as $marker) {
            self::assertSame(['epoch', 'cursor', 'ordinal', 'operation', 'before_school_id', 'after_school_id'], array_keys($marker));
            self::assertSame($marker['operation'] === 'INSERT' ? null : $school->id, $marker['before_school_id']);
            self::assertSame($marker['operation'] === 'DELETE' ? null : $school->id, $marker['after_school_id']);
        }
        foreach ([$this->user, $this->actor, $first->id, $year->id, ...$ids, $replacement, 'PRIVATE-BLANK', '2026-06-20', 'with_honors', 'created_at'] as $excluded) {
            self::assertStringNotContainsString($excluded, json_encode($markers, JSON_THROW_ON_ERROR));
        }
    }

    public function test_pg16_merge_captures_insert_update_and_delete_under_one_cursor(): void
    {
        [$school, $first, $year] = $this->document();
        $second = $this->tenant($school->id, fn () => EducationDocument::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'student_id' => $this->user, 'issued_by' => $this->actor]));
        $new = (string) Str::uuid7();
        $cut = $this->cut();
        $this->pdo()->prepare("MERGE INTO school.idt_education_documents t USING (VALUES (?::uuid,'update'),(?::uuid,'delete'),(?::uuid,'insert')) s(id,action)
            ON t.id=s.id WHEN MATCHED AND s.action='delete' THEN DELETE WHEN MATCHED THEN UPDATE SET with_honors=true
            WHEN NOT MATCHED THEN INSERT (id,school_id,student_id,academic_year_id,level,blank_number,registry_no,issued_on,issued_by)
            VALUES (s.id,?::uuid,?::uuid,?::uuid,'basic_general','PRIVATE-MERGE',20001,'2026-06-20',?::uuid)")->execute([$first->id, $second->id, $new, $school->id, $this->user, $year->id, $this->actor]);
        $markers = array_slice($this->markers(), 2);
        $ops = array_column($markers, 'operation');
        sort($ops);
        self::assertSame(['DELETE', 'INSERT', 'UPDATE'], $ops);
        self::assertSame([1, 2, 3], array_column($markers, 'ordinal'));
        self::assertSame([(string) ((int) $cut->cursor + 1)], array_values(array_unique(array_column($markers, 'cursor'))));
    }

    public function test_model_reporting_fields_conservative_updates_school_moves_and_retention(): void
    {
        [$school, $document, $year] = $this->document();
        $this->tenant($school->id, function () use ($school, $document, $year): void {
            $facts = app(GovernmentSchoolFacts::class);
            $counts = fn (): array => $facts->reportCounts($school->id, $year->id, '2026-06-30', '2025-09-01');
            self::assertSame(1, $counts()['certificates_issued_count']);
            self::assertSame(0, $counts()['certificates_with_honors_count']);
            foreach (['with_honors' => true, 'issued_on' => '2026-07-01', 'blank_number' => 'PRIVATE-CORRECTION', 'received_at' => '2026-07-02'] as $field => $value) {
                $cut = $this->cut();
                $document->update([$field => $value]);
                self::assertSame((string) ((int) $cut->cursor + 1), $this->cut()->cursor, $field);
            }
            $cut = $this->cut();
            $document->update(['updated_at' => $document->updated_at->addSecond()]);
            self::assertSame((string) ((int) $cut->cursor + 1), $this->cut()->cursor, 'updated_at');
            self::assertSame(0, $counts()['certificates_issued_count']);
            $document->update(['issued_on' => '2026-06-20']);
            self::assertSame(1, $counts()['certificates_with_honors_count']);
            $duplicate = EducationDocument::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'student_id' => $this->user, 'issued_by' => $this->actor, 'doc_kind' => 'duplicate', 'replaces_document_id' => $document->id, 'with_honors' => true]);
            self::assertSame(1, $counts()['certificates_issued_count']);
            $cut = $this->cut();
            self::assertSame('retain', app(ContingentRetainHandler::class)->erase($this->user)->action);
            self::assertTrue($cut->equals($this->cut()));
            $duplicate->delete();
        });
        $other = School::factory()->create();
        $this->pdo()->prepare('UPDATE school.idt_education_documents SET school_id=? WHERE id=?')->execute([$other->id, $document->id]);
        $marker = array_slice($this->markers(), -1)[0];
        self::assertSame($school->id, $marker['before_school_id']);
        self::assertSame($other->id, $marker['after_school_id']);
        $this->tenant($school->id, fn () => self::assertSame(0, EducationDocument::query()->count()));
    }

    public function test_installed_fk_graph_restricts_parent_mutations_and_failed_writes_roll_back(): void
    {
        [$school, $document, $year] = $this->document();
        $order = $this->tenant($school->id, fn () => EnrollmentOrder::factory()->create(['school_id' => $school->id, 'signed_by' => $this->actor]));
        $this->pdo()->prepare('UPDATE school.idt_education_documents SET order_id=? WHERE id=?')->execute([$order->id, $document->id]);
        $this->tenant($school->id, fn () => EducationDocument::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'student_id' => $this->user, 'issued_by' => $this->actor, 'doc_kind' => 'duplicate', 'replaces_document_id' => $document->id]));
        $policies = $this->pdo()->query("SELECT sn.nspname||'.'||s.relname AS source,pn.nspname||'.'||p.relname AS parent,confdeltype,confupdtype FROM pg_constraint fk JOIN pg_class s ON s.oid=fk.conrelid JOIN pg_namespace sn ON sn.oid=s.relnamespace JOIN pg_class p ON p.oid=fk.confrelid JOIN pg_namespace pn ON pn.oid=p.relnamespace WHERE contype='f' AND (conrelid='school.idt_education_documents'::regclass OR confrelid='school.idt_education_documents'::regclass) ORDER BY parent")->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(4, $policies);
        self::assertSame(['school.idt_education_documents', 'school.idt_enrollment_orders', 'school.org_academic_years', 'school.org_schools'], array_column($policies, 'parent'));
        foreach ($policies as $policy) {
            self::assertSame('school.idt_education_documents', $policy['source']);
            self::assertSame('r', $policy['confdeltype']);
            self::assertSame('a', $policy['confupdtype']);
        }
        $cut = $this->cut();
        $markers = $this->markers();
        foreach (["UPDATE school.idt_education_documents SET level='invalid'", "UPDATE school.idt_education_documents SET doc_kind='invalid'", "UPDATE school.idt_education_documents SET student_id='01920000-0000-7000-8000-000000000099'", "UPDATE school.idt_education_documents SET issued_by='01920000-0000-7000-8000-000000000099'", "UPDATE school.idt_education_documents SET school_id='01920000-0000-7000-8000-000000000099'", "UPDATE school.idt_education_documents SET receipt_kind='mail',postal_ref=NULL", "UPDATE school.idt_education_documents SET blank_number='collision'", 'DELETE FROM school.org_schools', 'DELETE FROM school.org_academic_years', 'DELETE FROM school.idt_enrollment_orders', "DELETE FROM school.idt_education_documents WHERE id='{$document->id}'", "UPDATE school.idt_education_documents SET id='01920000-0000-7000-8000-000000000099' WHERE id='{$document->id}'"] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
            self::assertTrue($cut->equals($this->cut()));
            self::assertSame($markers, $this->markers());
        }
        $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on WHERE false');
        self::assertSame((string) ((int) $cut->cursor + 1), $this->cut()->cursor);
        self::assertSame($markers, $this->markers());
    }

    public function test_shared_prefix_provisional_cut_rollback_and_savepoints(): void
    {
        [$school, $document, $year] = $this->document();
        $class = $this->tenant($school->id, fn () => SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]));
        $this->tenant($school->id, function () use ($school, $class, $year): void {
            // Explicit source fixtures exercise real SQL participation, not live Journal/Files IO.
            $scale = GradeScale::factory()->create(['school_id' => $school->id]);
            $discipline = Discipline::factory()->create();
            $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'group_id' => null, 'teacher_id' => $this->actor, 'scale_id' => $scale->id, 'discipline_id' => $discipline->id]);
            $session = ClassSession::factory()->create(['school_id' => $school->id, 'class_subject_id' => $subject->id]);
            Attendance::factory()->create(['school_id' => $school->id, 'class_session_id' => $session->id, 'student_id' => $this->user, 'marked_by' => $this->actor]);
            Mark::factory()->create(['school_id' => $school->id, 'class_subject_id' => $subject->id, 'scale_id' => $scale->id, 'student_id' => $this->user, 'graded_by' => $this->actor]);
            $admission = GiaAdmission::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'student_id' => $this->user]);
            GiaResult::factory()->create(['school_id' => $school->id, 'student_id' => $this->user, 'admission_id' => $admission->id, 'discipline_id' => $discipline->id]);
        });
        $cut = $this->cut();
        $markers = $this->markers();
        $write = function () use ($school, $document, $year, $class): void {
            $this->pdo()->prepare('UPDATE school.idt_education_documents SET issued_on=issued_on WHERE id=?')->execute([$document->id]);
            $this->pdo()->prepare('UPDATE school.org_schools SET timezone=timezone WHERE id=?')->execute([$school->id]);
            $this->pdo()->prepare('UPDATE school.org_academic_years SET name=name WHERE id=?')->execute([$year->id]);
            $this->pdo()->prepare("INSERT INTO school.idt_school_enrollments(id,student_id,school_id,enrolled_at) VALUES (?,?,?,'2026-09-01')")->execute([(string) Str::uuid7(), $this->user, $school->id]);
            $this->pdo()->prepare("INSERT INTO school.idt_student_enrollments(id,student_id,school_id,class_id,enrolled_at) VALUES (?,?,?,?,'2026-09-01')")->execute([(string) Str::uuid7(), $this->user, $school->id, $class->id]);
            $this->pdo()->prepare('INSERT INTO school.idt_school_staff(id,user_id,school_id) VALUES (?,?,?)')->execute([(string) Str::uuid7(), $this->actor, $school->id]);
            foreach (['jrn_attendance', 'jrn_marks', 'jrn_gia_admissions', 'jrn_gia_results'] as $table) {
                $this->pdo()->exec("UPDATE school.$table SET id=id");
            }
        };
        DB::beginTransaction();
        try {
            $write();
            try {
                $this->cut();
                self::fail('Provisional document cut disclosed.');
            } catch (LogicException $error) {
                self::assertStringContainsString('uncommitted', $error->getMessage());
            }
        } finally {
            DB::rollBack();
        }
        self::assertTrue($cut->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        DB::transaction($write);
        $after = $this->cut();
        self::assertSame($cut->epoch, $after->epoch);
        self::assertSame((string) ((int) $cut->cursor + 1), $after->cursor);
        $tables = ['idt_document_capture_changes', 'org_school_capture_changes', 'org_structure_capture_changes', 'idt_enrollment_capture_changes', 'idt_staff_capture_changes', 'jrn_reporting_capture_changes', 'jrn_gia_capture_changes'];
        $q = $this->pdo()->prepare(implode(' UNION ALL ', array_map(fn ($t) => "SELECT ordinal FROM school.$t WHERE cursor=?", $tables)).' ORDER BY ordinal');
        $q->execute(array_fill(0, count($tables), $after->cursor));
        self::assertSame(range(1, 10), $q->fetchAll(PDO::FETCH_COLUMN));
        DB::transaction(function (): void {
            $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
            try {
                DB::transaction(function (): void {
                    $this->pdo()->exec('DELETE FROM school.idt_education_documents');
                    throw new RuntimeException('document savepoint');
                });
            } catch (RuntimeException) {
            }
            $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
        });
        self::assertSame([1, 2], array_column(array_slice($this->markers(), -2), 'ordinal'));
    }

    #[DataProvider('lockModes')]
    public function test_application_prelocks_wait_before_document_rows(string $mode): void
    {
        [$school, $document] = $this->document();
        $cut = $this->cut();
        DB::beginTransaction();
        try {
            app(ReportingCapture::class)->lockBeforeMutation();
            $worker = $this->worker('prelock', '', [], ['school' => $school->id, 'row' => $document->id, 'lock' => $mode]);
            $this->waiting($worker);
            $this->pdo()->prepare('SELECT id FROM school.idt_education_documents WHERE id=? FOR UPDATE NOWAIT')->execute([$document->id]);
        } finally {
            DB::rollBack();
        }
        self::assertSame($cut->cursor, $this->finished($worker)['cursor']);
    }

    public static function lockModes(): array
    {
        return [['UPDATE'], ['NO KEY UPDATE'], ['SHARE'], ['KEY SHARE']];
    }

    public function test_prelocks_refuse_autocommit_and_alternate_connections_without_fencing_reads(): void
    {
        [$school] = $this->document();
        $cut = $this->cut();
        $this->tenant($school->id, fn () => EducationDocument::query()->get());
        try {
            $this->tenant($school->id, fn () => EducationDocument::query()->lockForUpdate()->get());
            self::fail('Autocommit document prelock accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('active local transaction', $error->getMessage());
        }
        config()->set('database.connections.document_capture_other', DB::connection()->getConfig());
        $other = DB::connection('document_capture_other');
        try {
            $this->tenant($school->id, fn () => $other->transaction(fn () => EducationDocument::on('document_capture_other')->lockForUpdate()->get()));
            self::fail('Alternate connection prelock accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('default connection', $error->getMessage());
        } finally {
            DB::purge('document_capture_other');
        }
        self::assertTrue($cut->equals($this->cut()));
    }

    #[DataProvider('outcomes')]
    public function test_independent_document_and_registry_writers_cannot_overtake(bool $commit, bool $documentFirst): void
    {
        [$school, $document] = $this->document();
        $before = $this->cut();
        DB::beginTransaction();
        try {
            $this->pdo()->exec($documentFirst ? 'UPDATE school.idt_education_documents SET issued_on=issued_on' : 'UPDATE school.org_schools SET timezone=timezone');
            $table = $documentFirst ? 'org_schools' : 'idt_education_documents';
            $id = $documentFirst ? $school->id : $document->id;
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

    public function test_custody_and_invoker_registration_survive_blanket_regrants_and_forged_triggers(): void
    {
        $this->document();
        $before = $this->cut();
        $markers = $this->markers();
        self::assertSame(['epoch', 'cursor', 'ordinal', 'operation', 'before_school_id', 'after_school_id'], $this->pdo()->query("SELECT attname FROM pg_attribute WHERE attrelid='school.idt_document_capture_changes'::regclass AND attnum>0 AND NOT attisdropped ORDER BY attnum")->fetchAll(PDO::FETCH_COLUMN));
        OwnerRuntimeFixture::restore();
        DB::statement('GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA school TO school_runtime');
        DB::unprepared(<<<'SQL'
CREATE TABLE school.document_capture_spoof(n int);
CREATE FUNCTION school.document_capture_spoof() RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER AS $$
BEGIN PERFORM school.org_reporting_capture_begin('school.idt_education_documents'); RETURN NEW; END $$;
CREATE TRIGGER spoof BEFORE INSERT ON school.document_capture_spoof FOR EACH ROW EXECUTE FUNCTION school.document_capture_spoof();
ALTER TABLE school.document_capture_spoof OWNER TO school_runtime;
CREATE TABLE school.document_capture_bad (LIKE school.idt_education_documents);
CREATE TRIGGER bad BEFORE INSERT ON school.document_capture_bad FOR EACH STATEMENT EXECUTE FUNCTION school.idt_document_capture_begin();
SQL);
        OwnerRuntimeFixture::connect();
        foreach (['INSERT INTO school.document_capture_spoof VALUES (1)', 'INSERT INTO school.document_capture_bad SELECT * FROM school.idt_education_documents',
            "SELECT school.org_reporting_capture_assert('school.idt_education_documents')", "SELECT school.org_reporting_capture_begin('school.idt_education_documents')",
            "SELECT school.org_reporting_capture_next('school.idt_education_documents')", "SELECT school.org_reporting_capture_current('school.idt_education_documents')",
            'SELECT school.idt_document_capture_begin()', 'SELECT school.idt_document_capture_row()', 'SELECT school.idt_document_capture_custody()',
            'INSERT INTO school.idt_document_capture_changes SELECT * FROM school.idt_document_capture_changes', 'UPDATE school.idt_document_capture_changes SET ordinal=ordinal+1',
            'DELETE FROM school.idt_document_capture_changes', 'TRUNCATE school.idt_document_capture_changes', 'TRUNCATE school.idt_education_documents CASCADE',
            'UPDATE school.org_school_capture_epoch SET cursor=cursor+1', 'ALTER TABLE school.idt_education_documents DISABLE TRIGGER ALL',
            'ALTER TABLE school.idt_document_capture_changes DISABLE TRIGGER ALL', 'ALTER FUNCTION school.idt_document_capture_row() OWNER TO school_runtime',
            "SET session_replication_role='replica'", 'SET ROLE school_owner'] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
        }
        self::assertTrue($before->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        self::assertSame(4, (int) $this->pdo()->query("SELECT count(*) FROM pg_trigger WHERE tgname LIKE 'idt_document_capture_%' AND tgenabled='A'")->fetchColumn());
        self::assertSame(4, (int) $this->pdo()->query("SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='school' AND p.proname LIKE 'org_reporting_capture_%' AND NOT p.prosecdef")->fetchColumn());
        OwnerRuntimeFixture::restore();
        $this->denied(fn () => $this->pdo()->exec('TRUNCATE school.idt_education_documents CASCADE'));
        OwnerRuntimeFixture::connect();
    }

    public function test_legacy_install_preserves_epoch_unknown_baseline_and_refuses_used_downgrade(): void
    {
        self::assertSame(['unknown', 'unknown'], $this->pdo()->query('SELECT historical_baseline,source_coverage FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_NUM));
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_07_120000_create_education_document_capture.php';
        $registration = require dirname(__DIR__, 4).'/SchoolOrg/database/migrations/2026_11_07_110000_register_contingent_document_capture.php';
        try {
            DB::transaction(fn () => $registration->down());
            self::fail('Installed document capture lost its registration.');
        } catch (LogicException $error) {
            self::assertStringContainsString('dependent Contingent document', $error->getMessage());
        }
        DB::transaction(fn () => $migration->down());
        DB::transaction(fn () => $registration->down());
        // Existing Journal participation survives removal of the document registration.
        $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value WHERE false');
        $this->pdo()->exec('UPDATE school.jrn_gia_results SET updated_at=updated_at WHERE false');
        // Restore carries fixture_admin's config name; ORM must retain the runtime connection name.
        config()->set('database.connections.pgsql.name', 'pgsql');
        OwnerRuntimeFixture::connect();
        $this->document();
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
        $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            self::fail('Used document custody was removed.');
        } catch (LogicException $error) {
            self::assertStringContainsString('used Contingent education document', $error->getMessage());
        }
        OwnerRuntimeFixture::connect();
    }

    public function test_original_port_and_older_registration_up_and_down_preserve_documents(): void
    {
        $this->document();
        $root = dirname(__DIR__, 4).'/SchoolOrg/database/migrations/';
        OwnerRuntimeFixture::restore();
        $port = require $root.'2026_11_07_030000_create_school_reporting_capture_port.php';
        DB::transaction(fn () => $port->up());
        foreach (['050000_register_contingent_staff_reporting_capture.php' => 'idt_staff_capture_begin',
            '070000_register_journal_reporting_capture.php' => 'jrn_reporting_capture_begin',
            '090000_register_journal_gia_capture.php' => 'jrn_gia_capture_begin'] as $file => $function) {
            $registration = require $root.'2026_11_07_'.$file;
            DB::transaction(fn () => $registration->up());
            OwnerRuntimeFixture::connect();
            $cut = $this->cut();
            $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
            self::assertSame((string) ((int) $cut->cursor + 1), $this->cut()->cursor);
            OwnerRuntimeFixture::restore();
            // Simulate removing only that older dependent inside a rolled-back trusted migration.
            DB::beginTransaction();
            try {
                DB::unprepared("ALTER FUNCTION school.$function() RENAME TO document_test_removed");
                $registration->down();
                $count = count($this->markers());
                $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
                self::assertCount($count + 1, $this->markers());
            } finally {
                DB::rollBack();
            }
        }
        try {
            DB::transaction(fn () => $port->down());
            self::fail('Port removed with document capture installed.');
        } catch (LogicException $error) {
            self::assertStringContainsString('dependent', $error->getMessage());
        }
        OwnerRuntimeFixture::connect();
        $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
    }

    public function test_missing_custody_and_cursor_or_ordinal_exhaustion_fail_atomically(): void
    {
        $this->document();
        $before = $this->cut();
        $markers = $this->markers();
        OwnerRuntimeFixture::restore();
        $this->denied(function (): void {
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('DELETE FROM school.org_school_capture_epoch');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
        });
        self::assertTrue($before->equals($this->cut()));
        $this->denied(function (): void {
            $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.org_school_capture_epoch SET last_ordinal=9223372036854775807');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on');
        });
        self::assertTrue($before->equals($this->cut()));
        DB::transaction(function (): void {
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.org_school_capture_epoch SET cursor=18446744073709551615');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
        });
        OwnerRuntimeFixture::connect();
        $this->denied(fn () => $this->pdo()->exec('UPDATE school.idt_education_documents SET issued_on=issued_on'));
        self::assertSame('18446744073709551615', $this->cut()->cursor);
        self::assertSame($markers, $this->markers());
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
        return $this->pdo()->query('SELECT epoch::text,cursor::text,ordinal,operation,before_school_id::text,after_school_id::text FROM school.idt_document_capture_changes ORDER BY school.idt_document_capture_changes.cursor,ordinal')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function denied(Closure $write): void
    {
        try {
            DB::transaction($write);
            self::fail('Document capture permitted an invalid mutation.');
        } catch (PDOException|QueryException $error) {
            self::assertNotEmpty($error->getCode());
        }
    }

    private function worker(string $mode, string $sql, array $bindings, array $extra = []): Process
    {
        $input = ['connection' => DB::connection()->getConfig(), 'mode' => $mode, 'sql' => $sql, 'bindings' => $bindings, ...$extra];
        $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/document-capture-worker.php'], getenv('EDUFY_TEST_APP'),
            ['EDUFY_DOCUMENT_CAPTURE_WORKER' => json_encode($input, JSON_THROW_ON_ERROR)], timeout: 30);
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
            if (DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname=current_database() AND application_name='document-capture-worker' AND wait_event_type='Lock') AS waiting")->waiting) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Document writer did not wait on the shared counter.');
    }

    private function finished(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school_runtime', $result['login']);

        return $result;
    }

    private function document(): array
    {
        $school = School::factory()->create();

        return $this->tenant($school->id, function () use ($school): array {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $document = EducationDocument::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id,
                'student_id' => $this->user, 'issued_by' => $this->actor]);

            return [$school, $document, $year];
        });
    }
}
