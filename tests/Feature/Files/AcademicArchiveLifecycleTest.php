<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use Files\Contracts\AttachFile;
use Files\Domain\Models\File;
use Files\Infrastructure\Erasure\FileErasureHandler;
use Government\Domain\Models\Country;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Models\Submission;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use Tests\Feature\Journal\Marks\JournalFixture;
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
        JournalFixture::run(fixture: $fixture, operation: fn (): mixed => $this->assertNull($file->fresh()->bytes_purged_at));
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
            JournalFixture::run(fixture: $fixture, operation: fn (): mixed => $this->assertNull(File::query()->findOrFail($fileId)->attachable_id));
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
}
