<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Contracts\SchoolPermissionReader;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use SchoolOrg\Tests\Support\ParentLinks;

uses(ServiceTestCase::class, RefreshDatabase::class);

/** Producer boundary of school.actor_context.resolve over the real HTTP kernel and PostgreSQL: one requested actor, its own school. */
const ACTOR_CONTEXT_BEARER = 'school-actor-context-test-bearer-001';
const ACTOR_REVIEW_PERMISSION = 'app.contingent.vetting.review';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'community', 'sha256' => hash('sha256', ACTOR_CONTEXT_BEARER), 'testing' => true,
        'operations' => ['school.actor_context.resolve']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    ParentLinks::current();
});

/** @param array<string, mixed> $payload */
function actorContextWire(array $payload, ?string $school, ?string $bearer = ACTOR_CONTEXT_BEARER, string $owner = 'school'): TestResponse
{
    $client = $bearer === null ? test()->flushHeaders() : test()->withToken($bearer);

    return $client->postJson('/internal/v1/actor-context/resolve', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'actor_context.resolve'],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

/** @return array<string, mixed> */
function actorContextSchool(): array
{
    $school = School::factory()->create();
    $ids = ['director' => (string) Str::uuid7(), 'teacher' => (string) Str::uuid7(), 'student' => (string) Str::uuid7(), 'nobody' => (string) Str::uuid7()];

    return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $ids): array {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $director = SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $ids['director'], 'position' => 'Director']);
        $teacher = SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $ids['teacher'], 'position' => 'teacher']);
        $verification = StaffVerification::factory()->create(['school_id' => $school->id, 'school_staff_id' => $teacher->id, 'status' => 'approved']);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'homeroom_staff_id' => $teacher->id]);
        $taught = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => $taught->id, 'group_id' => null, 'teacher_id' => $ids['teacher'], 'discipline_id' => Discipline::factory()]);
        StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $ids['student']]);

        return ['school' => $school, 'class' => $class, 'taught' => $taught, 'subject' => $subject, 'verification' => $verification, 'teacher_staff' => $teacher, 'director_staff' => $director, ...$ids];
    });
}

it('resolves the memberships, staff verification, classes and role of the requested actor in its own school', function (): void {
    $a = actorContextSchool();
    $school = $a['school']->id;
    $ask = fn (string $actor, array $permissions = []) => actorContextWire(['actor_id' => $actor, 'school_id' => $school, 'permissions' => $permissions, 'purpose' => 'authorization'], $school);

    $teacher = $ask($a['teacher']);
    expect($teacher->status())->toBe(200, (string) $teacher->getContent())
        ->and($teacher->json('data.result.actor_id'))->toBe($a['teacher'])
        ->and($teacher->json('data.result.memberships'))->toBe([[
            'school_id' => $school, 'student' => false, 'parent' => false, 'staff' => true, 'staff_verified' => true, 'positions' => ['teacher'],
            'homeroom_class_ids' => [$a['class']->id], 'teaching_class_ids' => [$a['taught']->id],
        ]])
        ->and($teacher->json('data.result.roles'))->toBe([]);

    $student = $ask($a['student'])->json('data.result.memberships');
    expect($student)->toHaveCount(1)->and($student[0]['student'])->toBeTrue()->and($student[0]['staff'])->toBeFalse()
        ->and($student[0]['staff_verified'])->toBeFalse()->and($student[0]['teaching_class_ids'])->toBe([]);

    // Unverified staff: a director without an approved verification is staff but not verified.
    $director = $ask($a['director'], [ACTOR_REVIEW_PERMISSION, 'app.unknown.permission']);
    $expected = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn (): ?string => app(SchoolPermissionReader::class)->roleFor($a['director'], ACTOR_REVIEW_PERMISSION));
    expect($director->json('data.result.memberships.0.staff'))->toBeTrue()
        ->and($director->json('data.result.memberships.0.staff_verified'))->toBeFalse()
        ->and($director->json('data.result.roles'))->toBe([['permission' => ACTOR_REVIEW_PERMISSION, 'role' => $expected], ['permission' => 'app.unknown.permission', 'role' => null]])
        ->and($expected)->not->toBeNull();

    expect($ask($a['nobody'])->json('data.result.memberships'))->toBe([]);
});

it('verifies only active staff with an approved verification and drops inactive staff', function (): void {
    $a = actorContextSchool();
    $school = $a['school']->id;
    $ask = fn (string $actor) => actorContextWire(['actor_id' => $actor, 'school_id' => $school, 'permissions' => [], 'purpose' => 'authorization'], $school)->json('data.result.memberships');
    $staff = app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): array {
        $ids = ['submitted' => (string) Str::uuid7(), 'rejected' => (string) Str::uuid7(), 'inactive' => (string) Str::uuid7()];
        foreach (['submitted', 'rejected'] as $status) {
            $row = SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $ids[$status], 'position' => 'teacher']);
            StaffVerification::factory()->create(['school_id' => $school, 'school_staff_id' => $row->id, 'status' => $status]);
        }
        $row = SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $ids['inactive'], 'position' => 'teacher', 'is_active' => false, 'fired_at' => '2026-06-01']);
        StaffVerification::factory()->create(['school_id' => $school, 'school_staff_id' => $row->id, 'status' => 'approved']);

        return $ids;
    });

    expect($ask($a['teacher'])[0]['staff_verified'])->toBeTrue()
        ->and($ask($staff['submitted'])[0])->toMatchArray(['staff' => true, 'staff_verified' => false])
        ->and($ask($staff['rejected'])[0])->toMatchArray(['staff' => true, 'staff_verified' => false])
        // An inactive staff row is no membership at all: nothing to verify and nothing to expose.
        ->and($ask($staff['inactive']))->toBe([]);
});

it('keeps decision_version stable for unchanged facts and moves it with real changes', function (): void {
    $a = actorContextSchool();
    $school = $a['school']->id;
    $version = fn () => actorContextWire(['actor_id' => $a['teacher'], 'school_id' => $school, 'permissions' => [ACTOR_REVIEW_PERMISSION], 'purpose' => 'authorization'], $school)->json('data.result.decision_version');

    $first = $version();
    expect($first)->toStartWith('v1:')->and($version())->toBe($first);

    // A newer teaching row with the same facts-shape changes the freshness component, not the facts.
    app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => ClassSubject::query()->whereKey($a['subject']->id)->update(['updated_at' => now()->addDay()]));
    $touched = $version();
    expect($touched)->not->toBe($first)->and($version())->toBe($touched);

    app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => ClassSubject::query()->whereKey($a['subject']->id)->delete());
    expect($version())->not->toBe($touched);
});

it('moves decision_version with a later updated_at of the local membership, staff and homeroom rows while the facts stay equal', function (): void {
    $a = actorContextSchool();
    $school = $a['school']->id;
    $ask = fn (string $actor) => actorContextWire(['actor_id' => $actor, 'school_id' => $school, 'permissions' => [ACTOR_REVIEW_PERMISSION], 'purpose' => 'authorization'], $school)->json('data.result');
    $touch = fn (string $model, array $where, int $days) => app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => EnrollmentFixture::run(fn () => $model::query()->where($where)->update(['updated_at' => now()->addDays($days)])));

    $teacher = $ask($a['teacher']);
    $student = $ask($a['student']);
    expect($ask($a['teacher']))->toBe($teacher)->and($ask($a['student']))->toBe($student);

    $touch(StudentEnrollment::class, ['student_id' => $a['student']], 10);
    $touchedStudent = $ask($a['student']);
    expect(Arr::except($touchedStudent, 'decision_version'))->toBe(Arr::except($student, 'decision_version'))
        ->and($touchedStudent['decision_version'])->not->toBe($student['decision_version'])
        ->and($ask($a['student']))->toBe($touchedStudent);

    $touch(SchoolStaff::class, ['user_id' => $a['teacher']], 11);
    $touchedStaff = $ask($a['teacher']);
    expect(Arr::except($touchedStaff, 'decision_version'))->toBe(Arr::except($teacher, 'decision_version'))
        ->and($touchedStaff['decision_version'])->not->toBe($teacher['decision_version']);

    $touch(SchoolClass::class, ['id' => $a['class']->id], 12);
    $touchedClass = $ask($a['teacher']);
    expect(Arr::except($touchedClass, 'decision_version'))->toBe(Arr::except($teacher, 'decision_version'))
        ->and($touchedClass['decision_version'])->not->toBe($touchedStaff['decision_version'])
        ->and($ask($a['teacher']))->toBe($touchedClass);
});

it('lists every school of only the requested actor on the platform scope and gives no role', function (): void {
    $a = actorContextSchool();
    $b = actorContextSchool();
    $shared = (string) Str::uuid7();
    foreach ([$a, $b] as $world) {
        app(TenantContext::class)->runFor(new TenantKey('school', $world['school']->id), fn () => SchoolStaff::factory()->create(['school_id' => $world['school']->id, 'user_id' => $shared, 'position' => 'admin']));
    }

    $response = actorContextWire(['actor_id' => $shared, 'school_id' => null, 'permissions' => [ACTOR_REVIEW_PERMISSION], 'purpose' => 'switcher'], null);
    $schools = [$a['school']->id, $b['school']->id];
    sort($schools);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and(array_column($response->json('data.result.memberships'), 'school_id'))->toBe($schools)
        ->and($response->json('data.result.roles'))->toBe([['permission' => ACTOR_REVIEW_PERMISSION, 'role' => null]]);

    $other = actorContextWire(['actor_id' => $a['teacher'], 'school_id' => null, 'permissions' => [], 'purpose' => 'switcher'], null);
    expect(array_column($other->json('data.result.memberships'), 'school_id'))->toBe([$a['school']->id])
        ->and($other->json('data.result.memberships.0.teaching_class_ids'))->toBe([$a['taught']->id])
        ->and(json_encode($other->json()))->not->toContain($shared);
});

it('never shows another school or another scope', function (): void {
    $a = actorContextSchool();
    $b = actorContextSchool();
    $mine = $a['school']->id;
    $payload = fn (?string $school) => ['actor_id' => $a['teacher'], 'school_id' => $school, 'permissions' => [], 'purpose' => 'authorization'];

    expect(actorContextWire($payload($b['school']->id), $mine)->status())->toBe(403)
        ->and(actorContextWire($payload(null), $mine)->status())->toBe(403)
        ->and(actorContextWire($payload($mine), null)->status())->toBe(403)
        ->and(actorContextWire($payload($mine), $mine, owner: 'identity')->status())->toBe(403);

    // Teacher of school A asked inside school B: memberships and classes of A are not visible there.
    $foreign = actorContextWire($payload($b['school']->id), $b['school']->id);
    expect($foreign->status())->toBe(200)->and($foreign->json('data.result.memberships'))->toBe([]);
});

it('rejects an invalid payload', function (): void {
    $school = actorContextSchool()['school']->id;
    $ok = ['actor_id' => (string) Str::uuid7(), 'school_id' => $school, 'permissions' => [], 'purpose' => 'authorization'];

    expect(actorContextWire([...$ok, 'actor_id' => 'not-a-uuid'], $school)->status())->toBe(422)
        ->and(actorContextWire([...$ok, 'school_id' => 'not-a-uuid'], $school)->status())->toBe(422)
        ->and(actorContextWire([...$ok, 'permissions' => 'x'], $school)->status())->toBe(422)
        ->and(actorContextWire([...$ok, 'permissions' => [1]], $school)->status())->toBe(422)
        ->and(actorContextWire([...$ok, 'permissions' => array_fill(0, 51, 'p')], $school)->status())->toBe(422)
        ->and(actorContextWire([...$ok, 'purpose' => ''], $school)->status())->toBe(422)
        ->and(actorContextWire(array_diff_key($ok, ['purpose' => 1]), $school)->status())->toBe(422)
        ->and(actorContextWire([...$ok, 'extra' => 1], $school)->status())->toBe(422);
});

it('refuses a missing or unknown bearer', function (): void {
    $school = actorContextSchool()['school']->id;
    $payload = ['actor_id' => (string) Str::uuid7(), 'school_id' => $school, 'permissions' => [], 'purpose' => 'authorization'];

    expect(actorContextWire($payload, $school, null)->status())->toBe(401)
        ->and(actorContextWire($payload, $school, 'an-unknown-bearer-secret-that-is-not-signed')->status())->toBe(401);
});

it('refuses a signed bearer without the operation grant', function (): void {
    $school = actorContextSchool()['school']->id;
    $payload = ['actor_id' => (string) Str::uuid7(), 'school_id' => $school, 'permissions' => [], 'purpose' => 'authorization'];
    config()->set('school.wire.credentials.0.operations', ['school.audience.resolve']);
    expect(actorContextWire($payload, $school)->status())->toBe(403);
});

it('registers the owner route of the declared operation', function (): void {
    $manifest = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/school/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
    $operations = array_values(array_filter($manifest['operations'], fn (array $op): bool => $op['id'] === 'school.actor_context.resolve'));
    expect($operations)->toHaveCount(1);
    expect(app('router')->getRoutes()->match(Request::create($operations[0]['path'], $operations[0]['method']))->uri())->toBe(ltrim($operations[0]['path'], '/'));
});
