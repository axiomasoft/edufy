<?php

declare(strict_types=1);

use Contingent\Domain\Models\StudentEnrollment;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Social\Application\Resolvers\ContourResolver;
use Social\Application\SocialGateException;
use Social\Application\Surfaces\ArchiveClassSurface;
use Social\Domain\Models\ClassSurface;
use Social\Domain\Models\PostMeta;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

it('archives a class surface only after the academic year ends and keeps history readable', function (): void {
    socialUseFakeDriver();

    $school = School::factory()->create();
    $actor = User::factory()->create();
    $student = User::factory()->create();

    socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $actor, $student): void {
        $year = AcademicYear::factory()->create([
            'school_id' => $school->id,
            'is_current' => true,
            'starts_on' => '2026-09-01',
            'ends_on' => '2027-05-31',
        ]);
        $class = SchoolClass::factory()->create([
            'school_id' => $school->id,
            'academic_year_id' => $year->id,
        ]);
        StudentEnrollment::factory()->create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'is_active' => false,
            'left_at' => '2027-05-31',
        ]);
        $meta = PostMeta::factory()->create([
            'school_id' => $school->id,
            'sockit_post_ref' => (string) Str::uuid7(),
        ]);

        expect(fn () => app(ArchiveClassSurface::class)->execute(classId: $class->id, archivedBy: $actor->id))
            ->toThrow(SocialGateException::class, 'Class surface cannot be archived before academic year completion.')
            ->and(ClassSurface::query()->count())->toBe(0);

        $year->update(['is_current' => false]);

        $surface = app(ArchiveClassSurface::class)->execute(classId: $class->id, archivedBy: $actor->id);

        expect($surface->archived_at)->not->toBeNull()
            ->and($surface->archived_by)->toBe($actor->id)
            ->and($surface->class_id)->toBe($class->id)
            ->and(SchoolClass::query()->whereKey($class->id)->exists())->toBeTrue()
            ->and(PostMeta::query()->whereKey($meta->id)->exists())->toBeTrue()
            ->and(app(ContourResolver::class)->classAudience(classId: $class->id, includeHistorical: true))->toContain($student->id)
            ->and(app(ArchiveClassSurface::class)->execute(classId: $class->id, archivedBy: $actor->id)->archived_at?->equalTo($surface->archived_at))->toBeTrue();
    });
});
