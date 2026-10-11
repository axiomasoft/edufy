<?php

declare(strict_types=1);

use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;

// C1.1: Timetable materializes through the Journal session writer of the same school service, so this file runs
// in the whole-app integration suite (tests/Integration), not in the Timetable-only application closure.
uses(RefreshDatabase::class);

it('resolves active students of a cross-class teaching group through the public contract', function (): void {
    $school = School::factory()->create();
    $studentA = User::factory()->create();
    $studentB = User::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', classSubjectKey($school)), function () use ($school, $studentA, $studentB): void {
        $year = AcademicYear::factory()->create(['school_id' => classSubjectKey($school)]);
        $classA = SchoolClass::factory()->create(['school_id' => classSubjectKey($school), 'academic_year_id' => classSubjectKey($year)]);
        $classB = SchoolClass::factory()->create(['school_id' => classSubjectKey($school), 'academic_year_id' => classSubjectKey($year)]);
        $discipline = Discipline::factory()->create();
        $group = ClassGroup::factory()->create([
            'school_id' => classSubjectKey($school),
            'academic_year_id' => classSubjectKey($year),
            'class_id' => null,
            'name' => 'Physics stream',
        ]);

        StudentEnrollment::factory()->create([
            'school_id' => classSubjectKey($school),
            'student_id' => classSubjectKey($studentA),
            'class_id' => classSubjectKey($classA),
        ]);
        StudentEnrollment::factory()->create([
            'school_id' => classSubjectKey($school),
            'student_id' => classSubjectKey($studentB),
            'class_id' => classSubjectKey($classB),
        ]);
        ClassGroupMember::factory()->create(['school_id' => classSubjectKey($school), 'group_id' => classSubjectKey($group), 'student_id' => classSubjectKey($studentA)]);
        ClassGroupMember::factory()->create(['school_id' => classSubjectKey($school), 'group_id' => classSubjectKey($group), 'student_id' => classSubjectKey($studentB)]);
        $subject = ClassSubject::factory()->create([
            'school_id' => classSubjectKey($school),
            'class_id' => null,
            'group_id' => classSubjectKey($group),
            'discipline_id' => classSubjectKey($discipline),
        ]);

        expect(app(abstract: ClassSubjectStudentReader::class)->studentIds(classSubjectId: classSubjectKey($subject)))
            ->toBe([classSubjectKey($studentA), classSubjectKey($studentB)]);
    });
});

it('enforces exactly one teaching recipient at the database boundary', function (): void {
    $school = School::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', classSubjectKey($school)), function () use ($school): void {
        $year = AcademicYear::factory()->create(['school_id' => classSubjectKey($school)]);
        $class = SchoolClass::factory()->create(['school_id' => classSubjectKey($school), 'academic_year_id' => classSubjectKey($year)]);
        $group = ClassGroup::factory()->create(['school_id' => classSubjectKey($school), 'academic_year_id' => classSubjectKey($year)]);
        $discipline = Discipline::factory()->create();
        $attributes = [
            'school_id' => classSubjectKey($school),
            'class_id' => classSubjectKey($class),
            'group_id' => classSubjectKey($group),
            'discipline_id' => classSubjectKey($discipline),
            'ai_enabled' => true,
        ];

        expect(fn () => ClassSubject::withoutEvents(fn () => ClassSubject::query()->create($attributes + ['id' => (string) Str::uuid7()])))
            ->toThrow(QueryException::class);
        expect(fn () => ClassSubject::withoutEvents(fn () => ClassSubject::query()->create(array_replace($attributes, [
            'id' => (string) Str::uuid7(),
            'class_id' => null,
            'group_id' => null,
        ]))))
            ->toThrow(QueryException::class);
    });
});

it('keeps class groups and teaching assignments tenant-scoped', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $fixturesA = classSubjectFixtures(school: $schoolA);
    $fixturesB = classSubjectFixtures(school: $schoolB);

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', classSubjectKey($schoolA)), function () use ($fixturesA, $fixturesB): void {
        expect(ClassGroup::query()->pluck('id')->all())->toBe([classSubjectKey($fixturesA['group'])])
            ->and(ClassSubject::query()->pluck('id')->all())->toBe([classSubjectKey($fixturesA['subject'])]);
        expect(ClassGroup::query()->find(classSubjectKey($fixturesB['group'])))->toBeNull()
            ->and(ClassSubject::query()->find(classSubjectKey($fixturesB['subject'])))->toBeNull();
    });
});

it('supports the discipline hierarchy through its self foreign key', function (): void {
    $parent = Discipline::factory()->create();
    $child = Discipline::factory()->create(['parent_id' => classSubjectKey($parent)]);

    expect($child->parent_id)->toBe(classSubjectKey($parent));
});

/** @return array{group: ClassGroup, subject: ClassSubject} */
function classSubjectFixtures(School $school): array
{
    return app(abstract: TenantContext::class)->runFor(new TenantKey('school', classSubjectKey($school)), function () use ($school): array {
        $year = AcademicYear::factory()->create(['school_id' => classSubjectKey($school)]);
        $class = SchoolClass::factory()->create(['school_id' => classSubjectKey($school), 'academic_year_id' => classSubjectKey($year)]);
        $group = ClassGroup::factory()->create(['school_id' => classSubjectKey($school), 'academic_year_id' => classSubjectKey($year), 'class_id' => classSubjectKey($class)]);
        $subject = ClassSubject::factory()->create([
            'school_id' => classSubjectKey($school),
            'class_id' => classSubjectKey($class),
            'group_id' => null,
            'discipline_id' => classSubjectKey(Discipline::factory()->create()),
        ]);

        return ['group' => $group, 'subject' => $subject];
    });
}

function classSubjectKey(Model $model): string
{
    $key = $model->getKey();

    if (! is_string($key)) {
        throw new LogicException('Class-subject fixture must persist UUID keys.');
    }

    return $key;
}
