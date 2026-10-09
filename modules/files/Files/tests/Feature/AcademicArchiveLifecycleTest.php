<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Database\Seeders\SetDefinitionsSeeder;
use Files\Contracts\AttachFile;
use Files\Contracts\Hold;
use Files\Contracts\ReleaseHold;
use Files\Domain\Models\File;
use Files\Infrastructure\Erasure\FileErasureHandler;
use Government\Domain\Models\Country;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Journal\Application\Finalization\FinalizeTerm;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Models\FinalizedStatementEntry;
use Journal\Domain\Models\Submission;
use Journal\Infrastructure\Lifecycle\StatementRetentionPolicy;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use Journal\Tests\Feature\Marks\JournalFixture;
use Tests\Support\EnrollmentFixture;
use Tests\TestCase;

final class AcademicArchiveLifecycleTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
        $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
    }

    public function test_a_returned_submission_attachment_is_preserved_by_retention_and_erasure(): void
    {
        $fixture = JournalFixture::make();
        $country = Country::query()->create(['code' => 'JA', 'name' => 'Journal archive country']);
        DB::transaction(callback: fn () => $fixture['school']->update(['country_id' => $country->id]));
        $assignmentId = JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): string {
            return app(AssignmentWriter::class)->issue(input: new AssignmentInput(
                classSubjectId: $fixture['subject']->id,
                source: 'teacher',
                description: 'Архивная сдача.',
                classId: $fixture['class']->id,
            ), actorId: $fixture['teacher']->id)->id;
        });

        $file = JournalFixture::run(fixture: $fixture, operation: function () use ($assignmentId, $fixture): File {
            app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $fixture['subject']->id, value: 'off');
            $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
            $file = File::factory()->create([
                'school_id' => $fixture['school']->id,
                'uploaded_by' => $fixture['student']->id,
                'created_at' => now()->subDays(800),
            ]);
            Storage::disk('testing')->put(path: $file->storage_key, contents: 'archived homework bytes');
            app(AttachFile::class)->attach(fileId: $file->id, attachableType: Submission::class, attachableId: $submission->id);
            app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $fixture['student']->id);
            app(ReviewAndReturn::class)->return(submissionId: $submission->id, actorId: $fixture['teacher']->id, value: '5');

            return $file;
        });

        $purge = app(RunRetentionPurge::class)->execute(contour: 'att_files')['att_files'];
        $erasure = app(TenantContext::class)->runPlatform(operation: fn () => app(FileErasureHandler::class)->erase(subjectUserId: $fixture['student']->id));

        $this->assertSame(0, $purge['purged']);
        $this->assertSame(1, $purge['skipped']['academic_archive']);
        $this->assertSame(1, $erasure->counts['retained']);
        $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
        JournalFixture::run(fixture: $fixture, operation: fn () => $this->assertNull($file->refresh()->bytes_purged_at));
    }

    public function test_a_late_attachment_cannot_bypass_the_purge_lifecycle_lease(): void
    {
        $fixture = JournalFixture::make();
        $assignmentId = JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): string {
            return app(AssignmentWriter::class)->issue(input: new AssignmentInput(
                classSubjectId: $fixture['subject']->id,
                source: 'teacher',
                description: 'Позднее вложение.',
                classId: $fixture['class']->id,
            ), actorId: $fixture['teacher']->id)->id;
        });
        [$submissionId, $fileId] = JournalFixture::run(fixture: $fixture, operation: function () use ($assignmentId, $fixture): array {
            app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $fixture['subject']->id, value: 'off');
            $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
            app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $fixture['student']->id);
            app(ReviewAndReturn::class)->return(submissionId: $submission->id, actorId: $fixture['teacher']->id, value: '5');
            $file = File::factory()->create(['school_id' => $fixture['school']->id, 'uploaded_by' => $fixture['student']->id]);

            return [$submission->id, $file->id];
        });

        config(['database.connections.archive_peer' => config('database.connections.pgsql')]);
        $peer = DB::connection('archive_peer');
        $key = 'file-retention:'.$fileId;
        $peer->select(query: 'SELECT pg_advisory_lock(hashtextextended(?, 0))', bindings: [$key]);
        try {
            try {
                JournalFixture::run(fixture: $fixture, operation: fn () => app(AttachFile::class)->attach(fileId: $fileId, attachableType: Submission::class, attachableId: $submissionId));
                $this->fail('Late attachment bypassed the purge lifecycle lease.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('lock timeout', $exception->getMessage());
            }
            JournalFixture::run(fixture: $fixture, operation: fn () => $this->assertNull(File::query()->findOrFail($fileId)->attachable_id));
        } finally {
            $peer->select(query: 'SELECT pg_advisory_unlock(hashtextextended(?, 0))', bindings: [$key]);
            DB::purge('archive_peer');
        }

        JournalFixture::run(fixture: $fixture, operation: function () use ($submissionId, $fileId): void {
            app(AttachFile::class)->attach(fileId: $fileId, attachableType: Submission::class, attachableId: $submissionId);
            $file = File::query()->findOrFail($fileId);

            $this->assertSame('academic_archive', $file->retention_hold_reason);
            $this->assertSame($submissionId, $file->attachable_id);
        });
    }

    public function test_statement_attachment_and_snapshot_survive_journal_retention_and_erasure_until_fifty_years_after_completion(): void
    {
        $f = JournalFixture::make();
        $country = Country::query()->create(['code' => 'AR', 'name' => 'Archive country']);
        DB::transaction(fn () => $f['school']->update(['country_id' => $country->id]));
        [$statement, $file] = JournalFixture::run($f, function () use ($f): array {
            $file = File::factory()->create(['school_id' => $f['school']->id, 'uploaded_by' => $f['teacher']->id, 'created_at' => now()->subDays(800)]);
            Storage::disk('testing')->put($file->storage_key, 'signed statement reference bytes');
            app(Hold::class)->hold(fileId: $file->id, until: now()->addYear(), reason: 'legal_hold');
            $statement = app(FinalizeTerm::class)->finalizeStatement(
                composition: [['student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id]],
                termId: $f['term']->id, actorId: $f['teacher']->id, idempotencyKey: 'archive-with-file', confirmed: true, signatureRef: $file->id,
            );
            $this->assertSame('legal_hold', $file->refresh()->retention_hold_reason);
            app(ReleaseHold::class)->release(fileId: $file->id);
            $this->assertSame('academic_archive', $file->refresh()->retention_hold_reason);
            app(ReleaseHold::class)->release(fileId: $file->id);
            $this->assertSame('academic_archive', $file->refresh()->retention_hold_reason);
            $unknownCompletion = app(StatementRetentionPolicy::class)->retainUntil($statement);
            $this->assertNull($unknownCompletion);
            $this->assertSame('academic_archive', $file->refresh()->retention_hold_reason);
            EnrollmentFixture::run(function () use ($f): void {
                StudentEnrollment::query()->where('student_id', $f['student']->id)->update(['is_active' => false, 'left_at' => '2026-09-14', 'left_reason' => 'graduation']);
                SchoolEnrollment::query()->where('student_id', $f['student']->id)->update(['status' => 'left', 'left_at' => '2026-09-14', 'exit_basis' => 'graduation']);
            });
            $this->assertSame('2076-09-14', app(StatementRetentionPolicy::class)->retainUntil($statement)?->format('Y-m-d'));

            return [$statement, $file];
        });
        $this->travelTo(CarbonImmutable::parse('2032-09-15', 'UTC'));
        app(RunRetentionPurge::class)->execute(contour: 'jrn_marks');
        $archive = app(RunRetentionPurge::class)->execute(contour: 'jrn_finalized_statements')['jrn_finalized_statements'];
        $erasure = app(TenantContext::class)->runPlatform(fn () => app(FileErasureHandler::class)->erase($f['teacher']->id));
        $this->assertSame(0, $archive['purged']);
        $this->assertSame(1, $erasure->counts['retained']);
        $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
        JournalFixture::run($f, function () use ($statement): void {
            $this->assertNotNull($statement->fresh());
            $this->assertNull(FinalizedStatementEntry::query()->where('statement_id', $statement->id)->firstOrFail()->mark_id);
        });
        $this->travelTo(CarbonImmutable::parse('2076-09-15', 'UTC'));
        JournalFixture::run($f, fn () => app(Hold::class)->hold(fileId: $file->id, until: now()->addDay(), reason: 'legal_hold'));
        // A legal hold remains effective beyond its date until explicitly released.
        $this->travelTo(CarbonImmutable::parse('2076-09-17', 'UTC'));
        $held = app(RunRetentionPurge::class)->execute(contour: 'jrn_finalized_statements')['jrn_finalized_statements'];
        $this->assertSame(0, $held['purged']);
        $this->assertSame(1, $held['skipped']['legal_hold']);
        $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
        JournalFixture::run($f, fn () => app(ReleaseHold::class)->release(fileId: $file->id));
        $archive = app(RunRetentionPurge::class)->execute(contour: 'jrn_finalized_statements')['jrn_finalized_statements'];
        $this->assertSame(1, $archive['purged']);
        JournalFixture::run($f, fn () => $this->assertNull($file->refresh()->retention_hold_reason));
        app(RunRetentionPurge::class)->execute(contour: 'att_files');
        $this->assertFalse(Storage::disk('testing')->exists($file->storage_key));
    }
}
