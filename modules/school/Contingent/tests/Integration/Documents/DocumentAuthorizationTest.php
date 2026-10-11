<?php

declare(strict_types=1);

namespace Contingent\Tests\Integration\Documents;

use Contingent\Contracts\StudentAcademicRecordReader;
use Contingent\Contracts\StudentFileExport;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Journal\Tests\Feature\Marks\JournalFixture;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\SchoolContextResolver;
use Tests\TestCase;

// C1.1: the scenario sets up through the Journal module of the same school service, so this file runs in the
// whole-app integration suite (tests/Integration), not in the Contingent-only application closure.
uses(RefreshDatabase::class);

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

    /**
     * C1.1: the explicit authorization context of the school service is the school tenant, entered only through the
     * membership-checked school context (B2 principal + school membership, SchoolContextResolver in tests). A staff
     * role without that context (platform scope) grants nothing.
     */
    public function test_permission_requires_an_explicit_authorization_context(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run(fixture: $f, operation: fn () => SchoolStaff::query()->where(column: 'user_id', operator: '=', value: $f['teacher']->id)->update(['position' => 'admin']));
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($f): void {
            expect(fn () => app(StudentFileExport::class)->export(studentId: $f['student']->id, actorId: $f['teacher']->id))->toThrow(LogicException::class);
        });
    }
}
