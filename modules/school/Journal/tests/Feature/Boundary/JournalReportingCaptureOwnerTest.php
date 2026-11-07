<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Boundary;

use Carbon\CarbonImmutable;
use Closure;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Events\EventBus;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Application\Finalization\FinalizeTerm;
use Journal\Application\Homework\ConfirmAiCheck;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Application\Ports\Files\AttachFile;
use Journal\Contracts\AbsenceInput;
use Journal\Contracts\AttendanceInput;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\FinalMarkInput;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\FinalizedStatement;
use Journal\Domain\Models\FinalizedStatementEntry;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Infrastructure\Clients\Files\HttpFilesArchiveAttachments;
use Journal\Infrastructure\Clients\Files\HttpFilesAttachFile;
use Journal\Infrastructure\Lifecycle\JournalRowRetention;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\ScriptedAccountHistory;
use Journal\Tests\Support\ScriptedFiles;
use LogicException;
use Mockery;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use SchoolOrg\Tests\Support\SchoolPolicy;
use Symfony\Component\Process\Process;

/** Q1 SQL-only proof. Files/history/AI/policy positives are explicit synthetic collaborators. */
final class JournalReportingCaptureOwnerTest extends ServiceTestCase
{
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        $this->runtime();
        $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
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

    public function test_manual_attendance_episode_apply_confirm_revert_and_restore_share_atomic_cuts(): void
    {
        $f = $this->world();
        JournalFixture::run($f, function () use ($f): void {
            $writer = app(AttendanceWriter::class);
            $cut = $this->cut();
            $writer->mark($f['session']->id, [new AttendanceInput($f['student']->id, 'absent')], $f['teacher']->id);
            $this->advanced($cut, ['attendance'], ['INSERT']);
            $before = Attendance::query()->sole()->getAttributes();
            $file = ScriptedFiles::current()->upload($f['school']->id);
            $cut = $this->cut();
            $episode = $writer->declare(new AbsenceInput(studentId: $f['student']->id, startsOn: '2026-09-14', endsOn: '2026-09-14', reason: 'sick', documentFileId: $file), $f['teacher']->id);
            $this->advanced($cut, ['attendance'], ['UPDATE']);
            $cut = $this->cut();
            $writer->apply($episode, $f['teacher']->id, true);
            $this->advanced($cut, ['attendance'], ['UPDATE']);
            $cut = $this->cut();
            $writer->revert($episode, $f['teacher']->id);
            $this->advanced($cut, ['attendance'], ['UPDATE']);
            self::assertSame($before, Attendance::query()->sole()->getAttributes());
            Attendance::query()->delete();
            $cut = $this->cut();
            $new = $writer->declare(new AbsenceInput(studentId: $f['student']->id, startsOn: '2026-09-14', endsOn: '2026-09-14', reason: 'family'), $f['teacher']->id);
            $this->advanced($cut, ['attendance'], ['INSERT']);
            $cut = $this->cut();
            $writer->revert($new, $f['teacher']->id);
            $this->advanced($cut, ['attendance'], ['DELETE']);
            self::assertSame(0, Attendance::query()->count());
        });
    }

    public function test_current_correction_term_year_exam_and_archived_correction_real_writers(): void
    {
        $f = $this->world();
        JournalFixture::run($f, function () use ($f): void {
            $cut = $this->cut();
            $mark = app(MarkWriter::class)->record(JournalFixture::input($f, '4'), $f['teacher']->id);
            $this->advanced($cut, ['mark'], ['INSERT']);
            $cut = $this->cut();
            app(MarkWriter::class)->correct($mark->id, '5', $f['teacher']->id);
            $this->advanced($cut, ['mark'], ['INSERT']);
            $finalizer = app(FinalizeTerm::class);
            $cut = $this->cut();
            $statement = $finalizer->finalizeStatement([['student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id]], $f['term']->id, $f['teacher']->id, 'capture-term', true);
            $this->advanced($cut, ['mark'], ['INSERT']);
            $term = FinalizedStatementEntry::query()->where('statement_id', $statement->id)->sole();
            $cut = $this->cut();
            $finalizer->correct($term->captured_mark_id, '4', $f['teacher']->id);
            $this->advanced($cut, ['mark'], ['INSERT']);
            self::assertSame('5', $term->fresh()->value);
            foreach (['exam', 'year'] as $kind) {
                $cut = $this->cut();
                $finalizer->finalizeFinal(new FinalMarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, academicYearId: $f['year']->id, kind: $kind, actorId: $f['teacher']->id, confirmed: true, manualValue: '4', termIds: [$f['term']->id]));
                $this->advanced($cut, ['mark'], ['INSERT']);
            }
            self::assertSame(4, FinalizedStatement::query()->count());
        });
    }

    public function test_homework_return_and_ai_confirm_use_real_sql_writers_with_explicit_collaborators(): void
    {
        $f = $this->world();
        JournalFixture::run($f, function () use ($f): void {
            $manual = $this->submission($f, 'submitted');
            $cut = $this->cut();
            app(ReviewAndReturn::class)->return($manual->id, $f['teacher']->id, '4');
            $this->advanced($cut, ['mark'], ['INSERT']);
            self::assertSame('returned', $manual->fresh()->status->value);
            $ai = $this->submission($f, 'ai_checked');
            $tasks = Mockery::mock(AgentTaskReader::class);
            $tasks->shouldReceive('isAwaitingConfirmation')->once()->with($ai->ai_task_id)->andReturnTrue();
            $tasks->shouldReceive('output')->twice()->with($ai->ai_task_id)->andReturn(['preview' => ['ai_suggested_value' => '5']]);
            $tasks->shouldReceive('isAttested')->once()->with($ai->ai_task_id)->andReturnTrue();
            $confirmation = Mockery::mock(TaskConfirmation::class);
            $confirmation->shouldReceive('confirm')->once()->with($ai->ai_task_id, $f['teacher']->id);
            app()->instance(AgentTaskReader::class, $tasks);
            app()->instance(TaskConfirmation::class, $confirmation);
            $cut = $this->cut();
            app(ConfirmAiCheck::class)->confirm($ai->id, $f['teacher']->id, '4');
            $this->advanced($cut, ['mark'], ['INSERT']);
            self::assertSame('ai_confirmed', Mark::query()->findOrFail($ai->fresh()->mark_id)->source->value);
        });
    }

    #[DataProvider('foreignPaths')]
    public function test_configured_foreign_paths_remain_unavailable_and_rollback_capture(string $path): void
    {
        $f = $this->world();
        JournalFixture::run($f, function () use ($f, $path): void {
            $submission = $this->submission($f, $path === 'ai' ? 'ai_checked' : 'submitted');
            // Real wire adapters and transaction probe. The synthetic HTTP handler must never be entered.
            $http = new MockHandler([new Response(500)]);
            $client = new WireClient(new ContractCatalog($this->contracts()), new OwnerEndpoint('school', 'files', 'http://127.0.0.1:9', str_repeat('a', 32), true), http: new Client(['handler' => $http]));
            $context = fn (string $purpose): CallContext => new CallContext((string) Str::uuid7(), (string) Str::uuid7(), ['type' => 'school', 'owner' => 'files', 'id' => $f['school']->id, 'purpose' => $purpose]);
            app()->instance(ArchiveAttachments::class, new HttpFilesArchiveAttachments($client, $context));
            app()->instance(AttachFile::class, new HttpFilesAttachFile($client, $context));
            $cut = $this->cut();
            $markers = $this->markers();
            $counts = $this->localCounts();
            try {
                match ($path) {
                    'return' => app(ReviewAndReturn::class)->return($submission->id, $f['teacher']->id, '4'),
                    'statement' => app(FinalizeTerm::class)->finalize($f['student']->id, $f['term']->id, [$f['subject']->id], $f['teacher']->id, true),
                    'proof' => app(AttendanceWriter::class)->declare(new AbsenceInput(studentId: $f['student']->id, startsOn: '2026-09-14', endsOn: '2026-09-14', reason: 'sick', documentFileId: (string) Str::uuid7()), $f['teacher']->id),
                    'ai' => app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, '4'),
                };
                self::fail('Configured foreign path unexpectedly committed.');
            } catch (CapabilityUnavailable) {
            }
            self::assertCount(1, $http);
            self::assertTrue($cut->equals($this->cut()));
            self::assertSame($markers, $this->markers());
            self::assertSame($counts, $this->localCounts());
            self::assertNull($submission->fresh()->mark_id);
        });
    }

    public static function foreignPaths(): array
    {
        return [['return'], ['statement'], ['proof'], ['ai']];
    }

    public function test_raw_bulk_cte_upsert_copy_merge_school_move_and_delete_keep_only_institutions(): void
    {
        $f = $this->world();
        $other = School::factory()->create();
        $ids = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        $columns = 'id,school_id,student_id,class_subject_id,mark_kind,value,numeric_value,scale_id,graded_by,created_at';
        $row = fn (string $id): array => [$id, $f['school']->id, $f['student']->id, $f['subject']->id, 'current', '4', '4.00', $f['scale']->id, $f['teacher']->id, '2026-09-14'];
        $cut = $this->cut();
        $this->pdo()->prepare("INSERT INTO school.jrn_marks ($columns) VALUES (?,?,?,?,?,?,?,?,?,?),(?,?,?,?,?,?,?,?,?,?)")->execute([...$row($ids[0]), ...$row($ids[1])]);
        $this->advanced($cut, ['mark', 'mark'], ['INSERT', 'INSERT']);
        $this->pdo()->prepare("INSERT INTO school.jrn_marks ($columns) VALUES (?,?,?,?,?,?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET numeric_value=EXCLUDED.numeric_value")->execute($row($ids[0]));
        $this->pdo()->prepare('WITH changed AS (UPDATE school.jrn_marks SET created_at=created_at WHERE id=? RETURNING id) SELECT id FROM changed')->execute([$ids[1]]);
        self::assertTrue($this->observer()->copyFromArray('school.jrn_marks', [implode("\t", $row($ids[2]))], "\t", '\N', $columns));
        $replacement = (string) Str::uuid7();
        $this->pdo()->prepare('UPDATE school.jrn_marks SET id=?,school_id=? WHERE id=?')->execute([$replacement, $other->id, $ids[2]]);
        $marker = array_slice($this->markers(), -1)[0];
        self::assertSame($f['school']->id, $marker['before_school_id']);
        self::assertSame($other->id, $marker['after_school_id']);
        $cut = $this->cut();
        $new = (string) Str::uuid7();
        $this->pdo()->prepare("MERGE INTO school.jrn_marks t USING (VALUES (?::uuid,'update'),(?::uuid,'delete'),(?::uuid,'insert')) s(id,action) ON t.id=s.id
            WHEN MATCHED AND s.action='delete' THEN DELETE WHEN MATCHED THEN UPDATE SET numeric_value=NULL
            WHEN NOT MATCHED THEN INSERT ($columns) VALUES (s.id,?::uuid,?::uuid,?::uuid,'current','4',4,?::uuid,?::uuid,'2026-09-14')")
            ->execute([$ids[0], $ids[1], $new, $f['school']->id, $f['student']->id, $f['subject']->id, $f['scale']->id, $f['teacher']->id]);
        $effects = array_slice($this->markers(), -3);
        $operations = array_column($effects, 'operation');
        sort($operations);
        self::assertSame(['DELETE', 'INSERT', 'UPDATE'], $operations);
        self::assertSame([1, 2, 3], array_column($effects, 'ordinal'));
        self::assertSame([(string) ((int) $cut->cursor + 1)], array_values(array_unique(array_column($effects, 'cursor'))));
        $this->pdo()->exec('DELETE FROM school.jrn_marks');
        foreach ($this->markers() as $marker) {
            self::assertSame(['epoch', 'cursor', 'ordinal', 'dataset', 'operation', 'before_school_id', 'after_school_id'], array_keys($marker));
        }
        foreach ([$f['student']->id, $f['teacher']->id, $f['subject']->id, $f['scale']->id, ...$ids, $replacement, $new, '2026-09-14', '4.00'] as $excluded) {
            self::assertStringNotContainsString($excluded, json_encode($this->markers(), JSON_THROW_ON_ERROR));
        }
    }

    public function test_attendance_raw_update_school_move_delete_and_constraint_failures_are_atomic(): void
    {
        $f = $this->world();
        JournalFixture::run($f, function () use ($f): void {
            app(AttendanceWriter::class)->mark($f['session']->id, [new AttendanceInput($f['student']->id, 'present')], $f['teacher']->id);
        });
        $other = School::factory()->create();
        $cut = $this->cut();
        $this->pdo()->prepare('UPDATE school.jrn_attendance SET school_id=?')->execute([$other->id]);
        $this->advanced($cut, ['attendance'], ['UPDATE']);
        $last = array_slice($this->markers(), -1)[0];
        self::assertSame([$f['school']->id, $other->id], [$last['before_school_id'], $last['after_school_id']]);
        $cut = $this->cut();
        $markers = $this->markers();
        foreach (["UPDATE school.jrn_attendance SET status='invalid'", "UPDATE school.jrn_attendance SET student_id='01920000-0000-7000-8000-000000000099'", 'DELETE FROM school.jrn_class_sessions', 'DELETE FROM school.org_schools'] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
            self::assertTrue($cut->equals($this->cut()));
            self::assertSame($markers, $this->markers());
        }
        $this->pdo()->exec('DELETE FROM school.jrn_attendance');
        $this->advanced($cut, ['attendance'], ['DELETE']);
    }

    public function test_shared_registry_structure_enrollment_staff_and_journal_ordinals_rollback_and_savepoints(): void
    {
        $f = $this->world();
        $cut = $this->cut();
        $write = function () use ($f): void {
            $this->pdo()->exec('UPDATE school.org_schools SET timezone=timezone');
            $this->pdo()->exec('UPDATE school.org_academic_years SET name=name');
            $this->pdo()->exec('UPDATE school.idt_school_enrollments SET enrolled_at=enrolled_at');
            $this->pdo()->exec('UPDATE school.idt_student_enrollments SET enrolled_at=enrolled_at');
            $this->pdo()->exec('UPDATE school.idt_school_staff SET hired_at=hired_at');
            JournalFixture::run($f, fn () => app(MarkWriter::class)->record(JournalFixture::input($f), $f['teacher']->id));
            JournalFixture::run($f, fn () => app(AttendanceWriter::class)->mark($f['session']->id, [new AttendanceInput($f['student']->id, 'present')], $f['teacher']->id));
        };
        $markers = $this->markers();
        DB::beginTransaction();
        $write();
        try {
            $this->cut();
            self::fail('Provisional Journal cut disclosed.');
        } catch (LogicException $error) {
            self::assertStringContainsString('uncommitted', $error->getMessage());
        }
        DB::rollBack();
        self::assertTrue($cut->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        DB::transaction($write);
        $after = $this->cut();
        self::assertSame($cut->epoch, $after->epoch);
        self::assertSame((string) ((int) $cut->cursor + 1), $after->cursor);
        $tables = ['org_school_capture_changes', 'org_structure_capture_changes', 'idt_enrollment_capture_changes', 'idt_staff_capture_changes', 'jrn_reporting_capture_changes'];
        $q = $this->pdo()->prepare(implode(' UNION ALL ', array_map(fn ($t) => "SELECT ordinal FROM school.$t WHERE cursor=?", $tables)).' ORDER BY ordinal');
        $q->execute(array_fill(0, 5, $after->cursor));
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $q->fetchAll(PDO::FETCH_COLUMN));
        DB::transaction(function (): void {
            $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value');
            try {
                DB::transaction(function (): void {
                    $this->pdo()->exec('DELETE FROM school.jrn_marks');
                    throw new RuntimeException('Journal savepoint');
                });
            } catch (RuntimeException) {
            }
            $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value');
        });
        self::assertSame([1, 2], array_column(array_slice($this->markers(), -2), 'ordinal'));
    }

    public function test_late_publication_failure_and_unauthorized_source_write_leave_no_capture_effect(): void
    {
        $f = $this->world();
        JournalFixture::run($f, function () use ($f): void {
            $cut = $this->cut();
            try {
                app(MarkWriter::class)->record(JournalFixture::input($f), $f['student']->id);
                self::fail('Student wrote a mark.');
            } catch (JournalException) {
            }
            self::assertTrue($cut->equals($this->cut()));
            $bus = Mockery::mock(EventBus::class);
            $bus->shouldReceive('publish')->once()->andThrow(new RuntimeException('Journal late publication'));
            app()->instance(EventBus::class, $bus);
            $counts = $this->localCounts();
            try {
                app(MarkWriter::class)->record(JournalFixture::input($f), $f['teacher']->id);
                self::fail('Failed publication committed.');
            } catch (RuntimeException $error) {
                self::assertSame('Journal late publication', $error->getMessage());
            }
            self::assertTrue($cut->equals($this->cut()));
            self::assertSame([], $this->markers());
            self::assertSame($counts, $this->localCounts());
        });
    }

    public function test_retention_delete_real_set_null_cascade_preserves_archive_and_no_extra_marker(): void
    {
        $f = $this->world();
        JournalFixture::run($f, function () use ($f): void {
            $statement = app(FinalizeTerm::class)->finalizeStatement([['student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id]], $f['term']->id, $f['teacher']->id, 'retention', true);
            $entry = FinalizedStatementEntry::query()->where('statement_id', $statement->id)->sole();
            $before = $entry->getAttributes();
            $cut = $this->cut();
            $this->travelTo(CarbonImmutable::parse('2032-09-15', 'UTC'));
            $result = app(JournalRowRetention::class)->purge(CarbonImmutable::now());
            self::assertSame(1, $result->purged);
            $this->advanced($cut, ['mark'], ['DELETE']);
            $before['mark_id'] = null;
            self::assertSame($before, $entry->fresh()->getAttributes());
            self::assertSame(0, Mark::query()->count());
        });
        $policies = $this->pdo()->query("SELECT conname,confdeltype,confupdtype,n.nspname||'.'||c.relname AS relation FROM pg_constraint fk JOIN pg_class c ON c.oid=fk.conrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE contype='f' AND (conrelid IN ('school.jrn_attendance'::regclass,'school.jrn_marks'::regclass) OR confrelid IN ('school.jrn_attendance'::regclass,'school.jrn_marks'::regclass)) ORDER BY conname")->fetchAll(PDO::FETCH_ASSOC);
        self::assertNotEmpty($policies);
        $setNull = array_values(array_filter($policies, fn ($p) => $p['confdeltype'] === 'n'));
        self::assertCount(1, $setNull);
        self::assertSame('school.jrn_finalized_statement_entries', $setNull[0]['relation']);
        foreach ($policies as $policy) {
            self::assertContains($policy['confdeltype'], ['r', 'n'], $policy['conname']);
            self::assertContains($policy['confupdtype'], ['a', 'r'], $policy['conname']);
        }
    }

    #[DataProvider('outcomes')]
    public function test_independent_registry_and_journal_writers_cannot_overtake(bool $commit, bool $journalFirst): void
    {
        $f = $this->world();
        JournalFixture::run($f, fn () => app(MarkWriter::class)->record(JournalFixture::input($f), $f['teacher']->id));
        $cut = $this->cut();
        DB::beginTransaction();
        try {
            $this->pdo()->exec($journalFirst ? 'UPDATE school.jrn_marks SET numeric_value=numeric_value' : 'UPDATE school.org_schools SET timezone=timezone');
            $table = $journalFirst ? 'org_schools' : 'jrn_marks';
            $worker = $this->worker('pdo', "UPDATE school.$table SET id=id", [], $f['school']->id);
            $this->waiting($worker);
            self::assertSame($cut->cursor, $this->observer()->query('SELECT cursor::text FROM school.org_school_capture_epoch')->fetchColumn());
            $this->pdo()->query("SELECT id FROM school.$table FOR UPDATE NOWAIT");
            $commit ? DB::commit() : DB::rollBack();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        self::assertSame((string) ((int) $cut->cursor + ($commit ? 2 : 1)), $this->finished($worker)['cursor']);
    }

    public static function outcomes(): array
    {
        return [[true, true], [false, true], [true, false], [false, false]];
    }

    #[DataProvider('prelocks')]
    public function test_application_predecessors_wait_before_owning_rows_or_advisories(string $kind): void
    {
        $f = $this->world();
        JournalFixture::run($f, function () use ($f): void {
            app(MarkWriter::class)->record(JournalFixture::input($f), $f['teacher']->id);
            app(AttendanceWriter::class)->mark($f['session']->id, [new AttendanceInput($f['student']->id, 'present')], $f['teacher']->id);
            $this->submission($f, 'submitted');
            app(FinalizeTerm::class)->finalizeStatement([['student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id]], $f['term']->id, $f['teacher']->id, 'prelock', true);
        });
        $isAdvisory = str_contains($kind, ':');
        $table = explode(' ', $kind)[0];
        $sql = $isAdvisory ? 'SELECT pg_advisory_xact_lock(hashtextextended(?,0))' : "SELECT id FROM school.$table FOR ".(str_ends_with($kind, 'share') ? 'SHARE' : 'UPDATE');
        $bindings = $isAdvisory ? [$kind] : [];
        $cut = $this->cut();
        DB::beginTransaction();
        try {
            app(ReportingCapture::class)->lockBeforeMutation();
            $worker = $this->worker('prelock', $sql, $bindings, $f['school']->id);
            $this->waiting($worker);
            if ($isAdvisory) {
                $q = $this->pdo()->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?,0))');
                $q->execute($bindings);
                self::assertTrue($q->fetchColumn());
            } else {
                $this->pdo()->query("SELECT id FROM school.$table FOR UPDATE NOWAIT");
            }
        } finally {
            DB::rollBack();
        }
        self::assertSame($cut->cursor, $this->finished($worker)['cursor']);
    }

    public static function prelocks(): array
    {
        return array_map(fn ($kind) => [$kind], ['jrn_marks', 'jrn_attendance', 'jrn_submissions', 'lsn_assignments share', 'jrn_submissions share', 'jrn_finalized_statements', 'school:attendance:student', 'statement:school:key', 'final-mark:student:subject:year:term', 'statement-corrections:school']);
    }

    public function test_prelocks_refuse_autocommit_and_alternate_connections_without_fencing_reads(): void
    {
        $f = $this->world();
        JournalFixture::run($f, fn () => Mark::query()->get());
        $cut = $this->cut();
        try {
            JournalFixture::run($f, fn () => Mark::query()->lockForUpdate()->get());
            self::fail('Autocommit prelock accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('active local transaction', $error->getMessage());
        }
        config()->set('database.connections.journal_capture_other', DB::connection()->getConfig());
        $other = DB::connection('journal_capture_other');
        try {
            JournalFixture::run($f, fn () => $other->transaction(fn () => Mark::on('journal_capture_other')->lockForUpdate()->get()));
            self::fail('Alternate connection prelock accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('default connection', $error->getMessage());
        } finally {
            DB::purge('journal_capture_other');
        }
        self::assertTrue($cut->equals($this->cut()));
    }

    public function test_custody_invoker_and_exact_registration_survive_regrants_and_forged_triggers(): void
    {
        $f = $this->world();
        JournalFixture::run($f, fn () => app(MarkWriter::class)->record(JournalFixture::input($f), $f['teacher']->id));
        $cut = $this->cut();
        $markers = $this->markers();
        OwnerRuntimeFixture::restore();
        DB::statement('GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA school TO school_runtime');
        DB::unprepared(<<<'SQL'
CREATE TABLE school.journal_capture_spoof(n int);
CREATE FUNCTION school.journal_capture_spoof() RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER AS $$
BEGIN PERFORM school.org_reporting_capture_begin('school.jrn_marks'); RETURN NEW; END $$;
CREATE TRIGGER spoof BEFORE INSERT ON school.journal_capture_spoof FOR EACH ROW EXECUTE FUNCTION school.journal_capture_spoof();
ALTER TABLE school.journal_capture_spoof OWNER TO school_runtime;
CREATE TABLE school.journal_capture_bad (LIKE school.jrn_marks);
CREATE TRIGGER bad BEFORE INSERT ON school.journal_capture_bad FOR EACH STATEMENT EXECUTE FUNCTION school.jrn_reporting_capture_begin();
SQL);
        $this->runtime();
        foreach (["INSERT INTO school.journal_capture_spoof VALUES(1)", 'INSERT INTO school.journal_capture_bad SELECT * FROM school.jrn_marks',
            "SELECT school.org_reporting_capture_assert('school.jrn_marks')", "SELECT school.org_reporting_capture_begin('school.jrn_marks')",
            "SELECT school.org_reporting_capture_next('school.jrn_marks')", "SELECT school.org_reporting_capture_current('school.jrn_marks')",
            'SELECT school.jrn_reporting_capture_begin()', 'SELECT school.jrn_reporting_capture_row()', 'SELECT school.jrn_reporting_capture_custody()',
            'INSERT INTO school.jrn_reporting_capture_changes SELECT * FROM school.jrn_reporting_capture_changes',
            'UPDATE school.jrn_reporting_capture_changes SET ordinal=ordinal+1', 'DELETE FROM school.jrn_reporting_capture_changes',
            'TRUNCATE school.jrn_reporting_capture_changes', 'TRUNCATE school.jrn_marks CASCADE', 'TRUNCATE school.jrn_attendance CASCADE',
            'UPDATE school.org_school_capture_epoch SET cursor=cursor+1', 'ALTER TABLE school.jrn_marks DISABLE TRIGGER ALL',
            'ALTER TABLE school.jrn_attendance DISABLE TRIGGER ALL', 'ALTER TABLE school.jrn_reporting_capture_changes DISABLE TRIGGER ALL',
            'ALTER FUNCTION school.jrn_reporting_capture_row() OWNER TO school_runtime', "SET session_replication_role='replica'", 'SET ROLE school_owner'] as $sql) {
            $this->denied(fn () => $this->pdo()->exec($sql));
        }
        self::assertTrue($cut->equals($this->cut()));
        self::assertSame($markers, $this->markers());
        self::assertSame(6, (int) $this->pdo()->query("SELECT count(*) FROM pg_trigger WHERE tgname LIKE 'jrn_reporting_capture_%' AND tgenabled='A'")->fetchColumn());
        self::assertSame(4, (int) $this->pdo()->query("SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='school' AND p.proname LIKE 'org_reporting_capture_%' AND NOT p.prosecdef")->fetchColumn());
        self::assertSame(['epoch', 'cursor', 'ordinal', 'dataset', 'operation', 'before_school_id', 'after_school_id'], $this->pdo()->query("SELECT attname FROM pg_attribute WHERE attrelid='school.jrn_reporting_capture_changes'::regclass AND attnum>0 AND NOT attisdropped ORDER BY attnum")->fetchAll(PDO::FETCH_COLUMN));
        OwnerRuntimeFixture::restore();
        $this->denied(fn () => $this->pdo()->exec('TRUNCATE school.jrn_marks CASCADE'));
        $this->runtime();
    }

    public function test_legacy_install_keeps_prefix_unknown_baseline_and_guards_registration_and_used_downgrade(): void
    {
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_07_080000_create_journal_reporting_capture.php';
        $registration = require dirname(__DIR__, 4).'/SchoolOrg/database/migrations/2026_11_07_070000_register_journal_reporting_capture.php';
        $port = require dirname(__DIR__, 4).'/SchoolOrg/database/migrations/2026_11_07_030000_create_school_reporting_capture_port.php';
        // Reapplying the original port must retain its installed later participants.
        DB::transaction(fn () => $port->up());
        $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value WHERE false');
        $this->pdo()->exec('UPDATE school.idt_school_staff SET hired_at=hired_at WHERE false');
        foreach ([$registration, $port] as $dependency) {
            try {
                DB::transaction(fn () => $dependency->down());
                self::fail('Installed Journal capture lost its port/registration.');
            } catch (LogicException $error) {
                self::assertStringContainsString('dependent', $error->getMessage());
            }
        }
        DB::transaction(fn () => $migration->down());
        DB::transaction(fn () => $registration->down());
        $this->runtime();
        $f = $this->world();
        JournalFixture::run($f, fn () => app(MarkWriter::class)->record(JournalFixture::input($f), $f['teacher']->id));
        $cut = $this->cut();
        OwnerRuntimeFixture::restore();
        DB::transaction(fn () => $registration->up());
        DB::transaction(fn () => $migration->up());
        $this->runtime();
        self::assertTrue($cut->equals($this->cut()));
        self::assertSame([], $this->markers());
        self::assertSame(['unknown', 'unknown'], $this->pdo()->query('SELECT historical_baseline,source_coverage FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_NUM));
        $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value');
        OwnerRuntimeFixture::restore();
        try {
            DB::transaction(fn () => $migration->down());
            self::fail('Used Journal capture custody removed.');
        } catch (LogicException $error) {
            self::assertStringContainsString('used Journal', $error->getMessage());
        }
        $this->runtime();
    }

    public function test_missing_counter_and_counter_or_ordinal_exhaustion_fail_atomically(): void
    {
        $f = $this->world();
        JournalFixture::run($f, fn () => app(MarkWriter::class)->record(JournalFixture::input($f), $f['teacher']->id));
        $cut = $this->cut();
        $markers = $this->markers();
        OwnerRuntimeFixture::restore();
        $this->denied(function (): void {
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('DELETE FROM school.org_school_capture_epoch');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value');
        });
        self::assertTrue($cut->equals($this->cut()));
        $this->denied(function (): void {
            $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.org_school_capture_epoch SET last_ordinal=9223372036854775807');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value');
        });
        self::assertTrue($cut->equals($this->cut()));
        DB::transaction(function (): void {
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch DISABLE TRIGGER org_school_capture_epoch_custody');
            $this->pdo()->exec('UPDATE school.org_school_capture_epoch SET cursor=18446744073709551615');
            $this->pdo()->exec('ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody');
        });
        $this->runtime();
        $this->denied(fn () => $this->pdo()->exec('UPDATE school.jrn_marks SET numeric_value=numeric_value'));
        self::assertSame('18446744073709551615', $this->cut()->cursor);
        self::assertSame($markers, $this->markers());
    }

    private function world(): array
    {
        SchoolPolicy::forEverySchool();
        ScriptedFiles::current();
        ScriptedAccountHistory::current();
        [$teacherId, $studentId] = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $school = School::factory()->create();
        return JournalFixture::run(['school' => $school], function () use ($school, $teacherId, $studentId): array {
            $teacher = CanonicalAccount::factory()->create(['id' => $teacherId]);
            $student = CanonicalAccount::factory()->create(['id' => $studentId]);
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $staff = SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $teacherId, 'position' => 'teacher']);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'homeroom_staff_id' => $staff->id]);
            EnrollmentFixture::run(operation: function () use ($school, $class, $studentId): void {
                SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $studentId, 'enrolled_at' => '2026-09-01']);
                StudentEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $studentId, 'class_id' => $class->id, 'enrolled_at' => '2026-09-01']);
            });
            $scale = GradeScale::factory()->create(['school_id' => $school->id, 'scale_type' => 'numeric_5', 'config' => ['values' => ['1', '2', '3', '4', '5']]]);
            $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'group_id' => null, 'teacher_id' => $teacherId, 'scale_id' => $scale->id, 'discipline_id' => Discipline::factory()]);
            $term = AcademicTerm::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
            $session = ClassSession::factory()->create(['school_id' => $school->id, 'class_subject_id' => $subject->id, 'planned_teacher_id' => $teacherId]);
            app(ClassSessionWriter::class)->conduct($session->id, $teacherId, 'SQL capture fixture');
            return compact('school', 'teacher', 'student', 'year', 'class', 'scale', 'subject', 'term', 'session');
        });
    }

    private function submission(array $f, string $status): Submission
    {
        $assignment = Assignment::factory()->create(['school_id' => $f['school']->id, 'class_subject_id' => $f['subject']->id, 'class_session_id' => $f['session']->id, 'student_id' => $f['student']->id, 'created_by' => $f['teacher']->id, 'term_id' => $f['term']->id]);
        return Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'term_id' => $f['term']->id, 'status' => $status, 'ai_task_id' => $status === 'ai_checked' ? (string) Str::uuid7() : null, 'submitted_at' => now()]);
    }

    private function contracts(): string
    {
        for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
            if (is_dir($dir.'/contracts/files')) {
                return $dir.'/contracts';
            }
        }
        throw new RuntimeException('Contracts directory unavailable.');
    }

    private function runtime(): void
    {
        config()->set('database.connections.pgsql.name', 'pgsql');
        OwnerRuntimeFixture::connect();
    }

    private function cut(): ReportingCaptureCut
    {
        return app(ReportingCapture::class)->capture();
    }

    private function advanced(ReportingCaptureCut $before, array $datasets, array $operations): void
    {
        $cut = $this->cut();
        self::assertSame($before->epoch, $cut->epoch);
        self::assertSame((string) ((int) $before->cursor + 1), $cut->cursor);
        $markers = array_values(array_filter($this->markers(), fn ($m) => $m['cursor'] === $cut->cursor));
        self::assertSame($datasets, array_column($markers, 'dataset'));
        self::assertSame($operations, array_column($markers, 'operation'));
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
        return $this->pdo()->query('SELECT epoch::text,cursor::text,ordinal,dataset,operation,before_school_id::text,after_school_id::text FROM school.jrn_reporting_capture_changes ORDER BY school.jrn_reporting_capture_changes.cursor,ordinal')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function localCounts(): array
    {
        return $this->pdo()->query('SELECT (SELECT count(*) FROM school.jrn_marks),(SELECT count(*) FROM school.jrn_attendance),(SELECT count(*) FROM school.jrn_absence_episodes),(SELECT count(*) FROM school.jrn_finalized_statements),(SELECT count(*) FROM school.jrn_finalized_statement_entries),(SELECT count(*) FROM school.carrier_audit),(SELECT count(*) FROM school.carrier_outbox)')->fetch(PDO::FETCH_NUM);
    }

    private function denied(Closure $write): void
    {
        try {
            DB::transaction($write);
            self::fail('Journal capture permitted an invalid mutation.');
        } catch (PDOException|QueryException $error) {
            self::assertNotEmpty($error->getCode());
        }
    }

    private function worker(string $mode, string $sql, array $bindings, string $school): Process
    {
        $input = ['connection' => DB::connection()->getConfig(), 'mode' => $mode, 'sql' => $sql, 'bindings' => $bindings, 'school' => $school];
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/journal-capture-worker.php'], getenv('EDUFY_TEST_APP'), ['EDUFY_JOURNAL_CAPTURE_WORKER' => json_encode($input, JSON_THROW_ON_ERROR)], timeout: 30);
        $process->start();
        $this->processes[] = $process;
        return $process;
    }

    private function waiting(Process $process): void
    {
        $deadline = microtime(true) + 15;
        do {
            $process->checkTimeout();
            self::assertTrue($process->isRunning(), $process->getErrorOutput());
            DB::select('SELECT pg_stat_clear_snapshot()');
            if (DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname=current_database() AND application_name='journal-capture-worker' AND wait_event_type='Lock') AS waiting")->waiting) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Journal writer did not wait on shared capture counter.');
    }

    private function finished(Process $process): array
    {
        self::assertSame(0, $process->wait(), $process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school_runtime', $result['login']);
        return $result;
    }
}
