<?php

declare(strict_types=1);

use Contingent\Contracts\CrisisStakeholderReader;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\ParentLinks;

uses(ServiceTestCase::class, RefreshDatabase::class);

/** Producer boundary of school.audience.resolve over the real HTTP kernel and PostgreSQL: ids only, in the caller's school. */
const AUDIENCE_RESOLVE_BEARER = 'school-audience-resolve-test-bearer-01';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'community', 'sha256' => hash('sha256', AUDIENCE_RESOLVE_BEARER), 'testing' => true,
        'operations' => ['school.audience.resolve']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    ParentLinks::current();
});

/** @param array<string, mixed> $payload */
function audienceResolveWire(array $payload, ?string $school, ?string $bearer = AUDIENCE_RESOLVE_BEARER, string $owner = 'school'): TestResponse
{
    $client = $bearer === null ? test()->flushHeaders() : test()->withToken($bearer);

    return $client->postJson('/internal/v1/audience/resolve', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'audience.resolve'],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

/** @return array<string, mixed> */
function audienceResolveSchool(): array
{
    $school = School::factory()->create();
    $ids = ['student' => (string) Str::uuid7(), 'left' => (string) Str::uuid7(), 'teacher' => (string) Str::uuid7(),
        'homeroom' => (string) Str::uuid7(), 'director' => (string) Str::uuid7()];

    return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $ids): array {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $homeroom = SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $ids['homeroom'], 'position' => 'teacher']);
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $ids['director'], 'position' => 'Director']);
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => (string) Str::uuid7(), 'position' => 'teacher', 'is_active' => false, 'fired_at' => '2026-06-01']);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'homeroom_staff_id' => $homeroom->id]);
        ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'group_id' => null, 'teacher_id' => $ids['teacher'], 'discipline_id' => Discipline::factory()]);
        StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $ids['student']]);
        StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $ids['left'], 'is_active' => false, 'left_at' => '2026-05-31']);

        return ['school' => $school, 'class' => $class, ...$ids];
    });
}

/** @param list<string> $ids @return list<string> */
function audienceResolveSorted(array $ids): array
{
    sort($ids);

    return $ids;
}

it('resolves every selector of its own school to ids only', function (): void {
    $a = audienceResolveSchool();
    $school = $a['school']->id;
    $class = $a['class']->id;
    $ids = fn (array $payload): array => audienceResolveWire(['school_id' => $school, ...$payload], $school)->json('data.result');

    $first = audienceResolveWire(['school_id' => $school, 'selector' => 'class_students', 'class_id' => $class, 'include_historical' => false], $school);
    expect($first->status())->toBe(200, (string) $first->getContent())
        ->and($first->json('data.result'))->toBe(['actor_ids' => [$a['student']], 'complete' => true])
        ->and($ids(['selector' => 'class_students', 'class_id' => $class, 'include_historical' => true])['actor_ids'])->toBe(audienceResolveSorted([$a['student'], $a['left']]))
        ->and($ids(['selector' => 'class_teachers', 'class_id' => $class])['actor_ids'])->toBe(audienceResolveSorted([$a['teacher'], $a['homeroom']]))
        ->and($ids(['selector' => 'school_students'])['actor_ids'])->toBe([$a['student']])
        ->and($ids(['selector' => 'school_staff'])['actor_ids'])->toBe(audienceResolveSorted([$a['homeroom'], $a['director']]))
        ->and($ids(['selector' => 'school_admins'])['actor_ids'])->toBe([$a['director']])
        ->and($ids(['selector' => 'permission_holders', 'permission' => 'app.contingent.vetting.review'])['actor_ids'])->toBe([$a['director']])
        ->and($ids(['selector' => 'permission_holders', 'permission' => 'app.unknown.permission'])['actor_ids'])->toBe([])
        ->and($ids(['selector' => 'crisis_stakeholders', 'student_id' => $a['student'], 'roles' => ['director', 'homeroom_teacher']])['actor_ids'])
        ->toBe(app(TenantContext::class)->runFor(new TenantKey('school', $school), fn (): array => app(CrisisStakeholderReader::class)->recipientUserIds($a['student'], ['director', 'homeroom_teacher'])))
        ->toBe([$a['director'], $a['homeroom']]);
});

it('never shows another school: scope mismatch, platform scope, foreign class and student', function (): void {
    $a = audienceResolveSchool();
    $b = audienceResolveSchool();
    $mine = $a['school']->id;

    expect(audienceResolveWire(['school_id' => $b['school']->id, 'selector' => 'school_students'], $mine)->status())->toBe(403)
        ->and(audienceResolveWire(['school_id' => $mine, 'selector' => 'school_students'], null)->status())->toBe(403)
        ->and(audienceResolveWire(['school_id' => null, 'selector' => 'school_students'], null)->status())->toBe(403)
        ->and(audienceResolveWire(['school_id' => $mine, 'selector' => 'school_students'], $mine, owner: 'identity')->status())->toBe(403)
        ->and(audienceResolveWire(['school_id' => $mine, 'selector' => 'class_students', 'class_id' => $b['class']->id, 'include_historical' => true], $mine)->json('data.result.actor_ids'))->toBe([])
        ->and(audienceResolveWire(['school_id' => $mine, 'selector' => 'class_teachers', 'class_id' => $b['class']->id], $mine)->json('data.result.actor_ids'))->toBe([])
        ->and(audienceResolveWire(['school_id' => $mine, 'selector' => 'crisis_stakeholders', 'student_id' => $b['student'], 'roles' => ['director']], $mine)->json('data.result.actor_ids'))->toBe([])
        ->and(audienceResolveWire(['school_id' => $mine, 'selector' => 'school_staff'], $mine)->json('data.result.actor_ids'))->not->toContain($b['director']);
});

it('rejects an invalid payload', function (): void {
    $school = audienceResolveSchool()['school']->id;

    expect(audienceResolveWire(['school_id' => $school, 'selector' => 'unknown'], $school)->status())->toBe(422)
        ->and(audienceResolveWire(['school_id' => 'not-a-uuid', 'selector' => 'school_staff'], $school)->status())->toBe(422)
        ->and(audienceResolveWire(['school_id' => $school], $school)->status())->toBe(422)
        ->and(audienceResolveWire(['school_id' => $school, 'selector' => 'school_staff', 'extra' => 1], $school)->status())->toBe(422)
        ->and(audienceResolveWire(['school_id' => $school, 'selector' => 'class_students'], $school)->status())->toBe(422)
        ->and(audienceResolveWire(['school_id' => $school, 'selector' => 'permission_holders'], $school)->status())->toBe(422)
        ->and(audienceResolveWire(['school_id' => $school, 'selector' => 'crisis_stakeholders', 'roles' => []], $school)->status())->toBe(422);
});

it('refuses a missing or unknown bearer', function (): void {
    $school = audienceResolveSchool()['school']->id;
    $payload = ['school_id' => $school, 'selector' => 'school_staff'];

    expect(audienceResolveWire($payload, $school, null)->status())->toBe(401)
        ->and(audienceResolveWire($payload, $school, 'an-unknown-bearer-secret-that-is-not-signed')->status())->toBe(401);
});

it('refuses a signed bearer without the operation grant', function (): void {
    $school = audienceResolveSchool()['school']->id;
    $payload = ['school_id' => $school, 'selector' => 'school_staff'];
    config()->set('school.wire.credentials.0.operations', ['school.school_audience.class_student_ids']);
    expect(audienceResolveWire($payload, $school)->status())->toBe(403);
});

it('registers the owner route of the declared operation', function (): void {
    $manifest = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/school/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
    $operations = array_values(array_filter($manifest['operations'], fn (array $op): bool => $op['id'] === 'school.audience.resolve'));
    expect($operations)->toHaveCount(1);
    expect(app('router')->getRoutes()->match(Request::create($operations[0]['path'], $operations[0]['method']))->uri())->toBe(ltrim($operations[0]['path'], '/'));
});
