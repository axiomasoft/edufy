<?php

declare(strict_types=1);

use Contingent\Application\Ports\Files\FileVisibility;
use Contingent\Application\Ports\Files\ScanStatus;
use Contingent\Contracts\StudentAcademicRecordReader;
use Contingent\Contracts\StudentFileExport;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Files\Contracts\PublishFile;
use Files\Contracts\ResolveDownload;
use Files\Domain\Models\File;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Journal\Tests\Feature\Marks\JournalFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Platform\Domain\Models\AuditLog;
use Tests\TestCase;

final class DocumentAuthorizationTest extends TestCase
{
    use DatabaseMigrations;

    #[DataProvider('deniedActors')]
    public function test_denies_student_file_export_without_permission(string $role): void
    {
        $f = JournalFixture::make();
        JournalFixture::run(fixture: $f, operation: function () use ($f, $role): void {
            $actor = match ($role) {
                'outsider', 'inactive admin', 'platform admin' => User::factory()->create(['is_platform_admin' => $role === 'platform admin']),
                default => $f[$role],
            };
            if ($role === 'inactive admin') {
                SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $actor->id, 'position' => 'admin', 'is_active' => false, 'fired_at' => now()->toDateString()]);
            }
            EducationDocument::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'academic_year_id' => $f['year']->id, 'issued_by' => $f['teacher']->id]);
            $reader = Mockery::mock(StudentAcademicRecordReader::class);
            $reader->shouldNotReceive('forStudent');
            app()->instance(StudentAcademicRecordReader::class, $reader);
            $reads = AuditLog::query()->where('access_kind', 'read')->count();
            expect(fn () => app(StudentFileExport::class)->export(studentId: $f['student']->id, actorId: $actor->id))->toThrow(LogicException::class);
            expect(AuditLog::query()->where('access_kind', 'read')->count())->toBe($reads);
        });
    }

    public static function deniedActors(): array
    {
        return array_map(static fn (string $role): array => [$role], ['student', 'parent', 'teacher', 'outsider', 'inactive admin', 'platform admin']);
    }

    #[DataProvider('authorizedRoles')]
    public function test_authorizes_export_and_audits_the_granting_role(string $position, string $role): void
    {
        $f = JournalFixture::make();
        $staff = JournalFixture::run(fixture: $f, operation: fn () => SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $f['student']->id, 'position' => $position]));
        app(SchoolContextResolver::class)->runForSchool(userId: $staff->user_id, schoolId: $f['school']->id, operation: function () use ($f, $staff, $role): void {
            $file = app(StudentFileExport::class)->export(studentId: $f['student']->id, actorId: $staff->user_id);
            expect($file->studentId)->toBe($f['student']->id);
            $audit = AuditLog::query()->where('action', 'contingent.student_file.exported')->sole();
            expect($audit->actor_role)->toBe($role)->and($audit->panel)->toBe('app')->and($audit->actor_id)->toBe($staff->user_id);
        });
    }

    public static function authorizedRoles(): array
    {
        return ['admin' => ['admin', 'school-admin'], 'director' => ['director', 'director']];
    }

    #[DataProvider('documentTypes')]
    public function test_intersects_participants_with_visibility_and_denies_publication(string $type): void
    {
        $f = JournalFixture::make();
        $admin = User::factory()->create();
        JournalFixture::run(fixture: $f, operation: fn () => SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $admin->id, 'position' => 'admin']));
        app(SchoolContextResolver::class)->runForSchool(userId: $admin->id, schoolId: $f['school']->id, operation: function () use ($f, $admin, $type): void {
            $document = $type === 'education'
                ? EducationDocument::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'academic_year_id' => $f['year']->id, 'issued_by' => $admin->id])
                : EnrollmentOrder::factory()->create(['school_id' => $f['school']->id, 'signed_by' => $admin->id]);
            $outsider = User::factory()->create();
            $otherStudent = User::factory()->create();
            $otherParent = User::factory()->create();
            SchoolEnrollment::factory()->create(['school_id' => $f['school']->id, 'student_id' => $otherStudent->id]);
            ParentLink::factory()->create(['parent_id' => $otherParent->id, 'student_id' => $otherStudent->id]);
            $file = File::factory()->create(['school_id' => $f['school']->id, 'uploaded_by' => $admin->id, 'attachable_type' => $document::class, 'attachable_id' => $document->id, 'scan_status' => ScanStatus::Clean]);
            foreach (FileVisibility::cases() as $visibility) {
                $file->forceFill(['visibility' => $visibility])->save();
                expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $admin->id)?->id)->toBe($file->id);
                foreach ([$outsider, $f['teacher'], $otherStudent, $otherParent] as $denied) {
                    expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $denied->id))->toBeNull();
                }
                foreach ([$f['student'], $f['parent']] as $participant) {
                    $canView = $type === 'education' && $visibility !== FileVisibility::Private;
                    expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $participant->id)?->id)->toBe($canView ? $file->id : null);
                }
                foreach ([$outsider, $admin, $f['student'], $f['parent']] as $actor) {
                    expect(fn () => app(PublishFile::class)->publish(fileId: $file->id, actorId: $actor->id))->toThrow(LogicException::class);
                    expect($file->fresh()->visibility)->toBe($visibility);
                }
            }
        });
    }

    public function test_denies_export_and_download_of_another_school_after_scope_reset(): void
    {
        $a = JournalFixture::make();
        $b = JournalFixture::make();
        $staff = User::factory()->create();
        foreach ([$a, $b] as $fixture) {
            JournalFixture::run(fixture: $fixture, operation: fn () => SchoolStaff::factory()->create(['school_id' => $fixture['school']->id, 'user_id' => $staff->id, 'position' => 'admin']));
        }
        $file = JournalFixture::run(fixture: $a, operation: function () use ($a, $staff): File {
            $document = EducationDocument::factory()->create(['school_id' => $a['school']->id, 'student_id' => $a['student']->id, 'academic_year_id' => $a['year']->id, 'issued_by' => $staff->id]);

            return File::factory()->create(['school_id' => $a['school']->id, 'uploaded_by' => $staff->id, 'attachable_type' => EducationDocument::class, 'attachable_id' => $document->id, 'scan_status' => ScanStatus::Clean]);
        });
        app(SchoolContextResolver::class)->runForSchool(userId: $staff->id, schoolId: $a['school']->id, operation: fn () => expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $staff->id)?->id)->toBe($file->id));
        app()->forgetScopedInstances();
        app(SchoolContextResolver::class)->runForSchool(userId: $staff->id, schoolId: $b['school']->id, operation: function () use ($a, $b, $staff, $file): void {
            expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $staff->id))->toBeNull();
            expect(fn () => app(StudentFileExport::class)->export(studentId: $a['student']->id, actorId: $staff->id))->toThrow(LogicException::class);
            $mismatched = File::factory()->create(['school_id' => $b['school']->id, 'uploaded_by' => $staff->id, 'attachable_type' => EducationDocument::class, 'attachable_id' => $file->attachable_id, 'scan_status' => ScanStatus::Clean]);
            expect(app(ResolveDownload::class)->resolve(fileId: $mismatched->id, actorId: $staff->id))->toBeNull();
        });
        app()->forgetScopedInstances();
        app(SchoolContextResolver::class)->runForSchool(userId: $staff->id, schoolId: $a['school']->id, operation: fn () => expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $staff->id)?->id)->toBe($file->id));
    }

    public function test_rechecks_staff_permission_and_account_liveness_on_each_document_read(): void
    {
        $f = JournalFixture::make();
        $staff = User::factory()->create();
        $membership = JournalFixture::run(fixture: $f, operation: fn () => SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $staff->id, 'position' => 'admin']));
        app(SchoolContextResolver::class)->runForSchool(userId: $staff->id, schoolId: $f['school']->id, operation: function () use ($f, $staff, $membership): void {
            $order = EnrollmentOrder::factory()->create(['school_id' => $f['school']->id, 'signed_by' => $staff->id]);
            $file = File::factory()->create(['school_id' => $f['school']->id, 'uploaded_by' => $staff->id, 'attachable_type' => EnrollmentOrder::class, 'attachable_id' => $order->id, 'scan_status' => ScanStatus::Clean, 'visibility' => FileVisibility::Private]);
            expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $staff->id)?->id)->toBe($file->id);
            $membership->update(['position' => 'teacher']);
            expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $staff->id))->toBeNull();
            expect(fn () => app(StudentFileExport::class)->export(studentId: $f['student']->id, actorId: $staff->id))->toThrow(LogicException::class);
            $membership->update(['position' => 'admin']);
            $staff->delete();
            expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $staff->id))->toBeNull();
        });
    }

    public function test_permission_requires_an_explicit_authorization_context(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run(fixture: $f, operation: function () use ($f): void {
            SchoolStaff::query()->where(column: 'user_id', operator: '=', value: $f['teacher']->id)->update(['position' => 'admin']);
            expect(fn () => app(StudentFileExport::class)->export(studentId: $f['student']->id, actorId: $f['teacher']->id))->toThrow(LogicException::class);
        });
    }

    public function test_media_consent_does_not_authorize_publication_of_a_raw_education_document(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run(fixture: $f, operation: function () use ($f): void {
            $document = EducationDocument::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'academic_year_id' => $f['year']->id, 'issued_by' => $f['teacher']->id]);
            Consent::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'parent_id' => $f['parent']->id, 'type' => 'media_publication']);
            expect(app(ConsentService::class)->current(studentId: $f['student']->id, type: 'media_publication', scope: ConsentScope::School, schoolId: $f['school']->id)?->granted)->toBeTrue();
            $file = File::factory()->create(['school_id' => $f['school']->id, 'uploaded_by' => $f['parent']->id, 'attachable_type' => EducationDocument::class, 'attachable_id' => $document->id, 'scan_status' => ScanStatus::Clean]);
            expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $f['parent']->id)?->id)->toBe($file->id);
            expect(fn () => app(PublishFile::class)->publish(fileId: $file->id, actorId: $f['parent']->id))->toThrow(LogicException::class);
            expect($file->fresh()->visibility)->toBe(FileVisibility::Participants);
        });
    }

    public static function documentTypes(): array
    {
        return [['education'], ['order']];
    }
}
