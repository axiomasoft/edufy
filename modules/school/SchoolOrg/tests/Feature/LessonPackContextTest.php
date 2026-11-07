<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\LessonPackSubjectAuthorityPort;
use SchoolOrg\Contracts\LessonTeachingBindingReader;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed UnavailableLessonPackSubjectAuthority by default in SchoolOrgServiceProvider', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $discipline = Discipline::factory()->create(['is_active' => true]);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $discipline): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'is_active' => true]);
        $subject = ClassSubject::query()->create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'discipline_id' => $discipline->id,
            'ai_enabled' => true,
        ]);

        expect(fn () => app(LessonTeachingBindingReader::class)->read('u1', 'u1', $school->id, $subject->id, '2026-10-15'))
            ->toThrow(CapabilityUnavailable::class);
    });
});

it('reads PG16 teaching binding across class, dated subgroup [joined_at, left_at), and cross-class group single-class vs ambiguous learner class resolution', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $discipline = Discipline::factory()->create(['is_active' => true]);
    $studentId = (string) Str::uuid7();
    $teacherId = (string) Str::uuid7();

    $resolvedClasses = [];
    app()->instance(LessonPackSubjectAuthorityPort::class, new class($resolvedClasses) implements LessonPackSubjectAuthorityPort
    {
        /** @param list<string> $resolvedClasses */
        public function __construct(public array &$resolvedClasses) {}

        public function authorizeSubjectAudience(
            string $actorId,
            string $learnerId,
            string $schoolId,
            string $classSubjectId,
            ?string $classId,
            ?string $groupId,
            string $lessonDate,
            string $purpose = 'school.lesson_pack.subject_audience',
        ): array {
            return [
                'allowed' => true,
                'resolved_learner_class_ids' => $this->resolvedClasses,
                'reason' => null,
            ];
        }
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use (
        $school,
        $discipline,
        $studentId,
        $teacherId,
        &$resolvedClasses,
    ): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $classA = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'is_active' => true]);
        $classB = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'is_active' => true]);
        $resolvedClasses = [$classA->id];
        $crossGroup = ClassGroup::query()->create([
            'school_id' => $school->id,
            'academic_year_id' => $year->id,
            'class_id' => null,
            'name' => 'Олимпиадная группа 7А/7Б',
            'kind' => 'elective',
            'is_active' => true,
        ]);

        ClassGroupMember::query()->create([
            'school_id' => $school->id,
            'group_id' => $crossGroup->id,
            'student_id' => $studentId,
            'joined_at' => '2026-09-01',
            'left_at' => '2026-10-16',
        ]);

        $subject = ClassSubject::query()->create([
            'school_id' => $school->id,
            'class_id' => null,
            'group_id' => $crossGroup->id,
            'discipline_id' => $discipline->id,
            'teacher_id' => $teacherId,
            'ai_enabled' => true,
        ]);

        $reader = app(LessonTeachingBindingReader::class);

        // Active on 2026-10-15 (< left_at) with single proven learner class:
        $available = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-15');
        expect($available->status)->toBe('available')
            ->and($available->classId)->toBe($classA->id)
            ->and($available->groupId)->toBe($crossGroup->id)
            ->and($available->teacherId)->toBe($teacherId);

        // Inactive on 2026-10-16 (== left_at, since [joined_at, left_at) is half-open):
        $expiredMember = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-16');
        expect($expiredMember->status)->toBe('denied')
            ->and($expiredMember->reason)->toBe('group_membership_inactive_on_date');

        // Ambiguous cross-class group (0 or 2 candidate classes) fails closed with conflict:
        $resolvedClasses = [$classA->id, $classB->id];
        $conflict = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-15');
        expect($conflict->status)->toBe('conflict')
            ->and($conflict->reason)->toBe('cross_class_group_learner_class_unresolved');
    });
});
