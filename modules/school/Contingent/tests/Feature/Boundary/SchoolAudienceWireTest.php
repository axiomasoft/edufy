<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount;

uses(RefreshDatabase::class);

/**
 * C1.2 producer boundary: school.school_audience.* for community audiences over the real HTTP kernel and PostgreSQL.
 * Ids only, always in the caller's school scope; another school's class or roster is never visible.
 */
const SCHOOL_AUDIENCE_BEARER = 'school-audience-test-bearer-secret-01';

beforeEach(function (): void {
    CanonicalAccount::acceptCanonicalReferences();
    config()->set('school.wire.credentials', [['caller' => 'community', 'sha256' => hash('sha256', SCHOOL_AUDIENCE_BEARER), 'testing' => true, 'operations' => [
        'school.school_audience.is_student_enrolled', 'school.school_audience.class_student_ids', 'school.school_audience.class_teacher_user_ids',
        'school.school_audience.school_student_ids', 'school.school_audience.school_staff_user_ids', 'school.school_audience.class_archive_facts']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

/** @param array<string, mixed> $payload */
function audienceWire(string $op, array $payload, ?string $school): TestResponse
{
    return test()->withToken(SCHOOL_AUDIENCE_BEARER)->postJson('/internal/v1/school-audience/'.$op, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'school_audience.'.str_replace('-', '_', $op)],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

/** @return array{school: School, class: SchoolClass, year: AcademicYear, active: string, left: string, leave: string, teacher: string, homeroom: string, staff: string} */
function audienceSchool(): array
{
    $school = School::factory()->create();
    $ids = ['active' => (string) Str::uuid7(), 'left' => (string) Str::uuid7(), 'leave' => (string) Str::uuid7(),
        'teacher' => (string) Str::uuid7(), 'homeroom' => (string) Str::uuid7(), 'staff' => (string) Str::uuid7()];

    return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $ids): array {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $homeroom = SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $ids['homeroom'], 'position' => 'teacher']);
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $ids['staff'], 'position' => 'teacher']);
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => (string) Str::uuid7(), 'position' => 'teacher', 'is_active' => false, 'fired_at' => '2026-06-01']);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'homeroom_staff_id' => $homeroom->id]);
        ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'group_id' => null, 'teacher_id' => $ids['teacher'], 'discipline_id' => Discipline::factory()]);
        StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $ids['active']]);
        StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $ids['left'], 'is_active' => false, 'left_at' => '2026-05-31']);
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $ids['leave'], 'status' => 'academic_leave']);

        return ['school' => $school, 'class' => $class, 'year' => $year, ...$ids];
    });
}

/** @param list<string> $ids */
function sortedIds(array $ids): array
{
    sort($ids);

    return $ids;
}

it('answers roster reads of its own school with ids only', function (): void {
    $a = audienceSchool();
    $school = $a['school']->id;
    $class = $a['class']->id;

    $enrolled = audienceWire('is-student-enrolled', ['student_id' => $a['active'], 'school_id' => $school], $school);
    expect($enrolled->status())->toBe(200, (string) $enrolled->getContent())->and($enrolled->json('data.result'))->toBeTrue()
        ->and(audienceWire('is-student-enrolled', ['student_id' => $a['leave'], 'school_id' => $school], $school)->json('data.result'))->toBeTrue()
        ->and(audienceWire('is-student-enrolled', ['student_id' => $a['left'], 'school_id' => $school], $school)->json('data.result'))->toBeFalse();

    expect(audienceWire('class-student-ids', ['class_id' => $class, 'include_historical' => false], $school)->json('data.result'))->toBe([$a['active']])
        ->and(audienceWire('class-student-ids', ['class_id' => $class, 'include_historical' => true], $school)->json('data.result'))->toBe(sortedIds([$a['active'], $a['left']]))
        ->and(audienceWire('class-teacher-user-ids', ['class_id' => $class], $school)->json('data.result'))->toBe(sortedIds([$a['teacher'], $a['homeroom']]))
        ->and(audienceWire('school-student-ids', ['school_id' => $school], $school)->json('data.result'))->toBe(sortedIds([$a['active'], $a['leave']]))
        ->and(audienceWire('school-staff-user-ids', ['school_id' => $school], $school)->json('data.result'))->toBe(sortedIds([$a['homeroom'], $a['staff']]))
        ->and(audienceWire('class-archive-facts', ['class_id' => $class], $school)->json('data.result'))
        ->toBe(['school_id' => $school, 'class_id' => $class, 'year_is_current' => true]);
});

it('never shows another school: tenant mismatch, foreign class, platform scope', function (): void {
    $a = audienceSchool();
    $b = audienceSchool();

    expect(audienceWire('school-student-ids', ['school_id' => $b['school']->id], $a['school']->id)->status())->toBe(403)
        ->and(audienceWire('is-student-enrolled', ['student_id' => $b['active'], 'school_id' => $b['school']->id], $a['school']->id)->status())->toBe(403)
        ->and(audienceWire('class-student-ids', ['class_id' => $b['class']->id, 'include_historical' => true], $a['school']->id)->json('data.result'))->toBe([])
        ->and(audienceWire('class-teacher-user-ids', ['class_id' => $b['class']->id], $a['school']->id)->json('data.result'))->toBe([])
        ->and(audienceWire('class-archive-facts', ['class_id' => $b['class']->id], $a['school']->id)->status())->toBe(404)
        ->and(audienceWire('class-student-ids', ['class_id' => $a['class']->id, 'include_historical' => true], null)->status())->toBe(403)
        ->and(audienceWire('school-staff-user-ids', ['school_id' => $a['school']->id], null)->status())->toBe(403)
        ->and(audienceWire('class-student-ids', ['class_id' => 'not-a-uuid', 'include_historical' => true], $a['school']->id)->status())->toBe(422);
});
