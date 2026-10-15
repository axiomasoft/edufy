<?php

declare(strict_types=1);

use Contingent\Contracts\SchoolMembershipReader;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\ParentLinks;

uses(ServiceTestCase::class, RefreshDatabase::class);

const MEMBERSHIP_BEARER = 'school-membership-test-bearer-secret-01';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'identity', 'sha256' => hash('sha256', MEMBERSHIP_BEARER), 'testing' => true,
        'operations' => ['school.school_membership_reader.school_ids', 'school.school_membership_reader.in_school',
            'school.school_membership_reader.active_staff_user_ids', 'school.school_membership_reader.admin_director_staff_user_ids']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
    ParentLinks::current();
});

function membershipWire(string $method, array $payload, ?string $school, string $owner = 'school'): TestResponse
{
    return test()->withToken(MEMBERSHIP_BEARER)->postJson('/internal/v1/school-membership-reader/'.$method, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'membership.read'],
        'reason' => null, 'payload' => (object) $payload, 'expected_revision' => null,
    ]);
}

function membershipSchool(string $student): School
{
    $school = School::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): void {
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student]);
    });

    return $school;
}

it('serves the existing directory selector without granting a tenant', function (): void {
    $student = (string) Str::uuid7();
    $a = membershipSchool($student);
    $b = membershipSchool($student);
    $expected = [$a->id, $b->id];
    sort($expected);
    $native = app(TenantContext::class)->runFor(new TenantKey('platform', null), fn () => app(SchoolMembershipReader::class)->schoolIds($student));
    expect($native)->toBe($expected);
    $response = membershipWire('school-ids', ['user_id' => $student], null);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result'))->toBe($expected)
        ->and(membershipWire('school-ids', ['user_id' => (string) Str::uuid7()], null)->json('data.result'))->toBe([]);
});

it('returns native student parent and staff facts only within the requested school', function (): void {
    $student = (string) Str::uuid7();
    $parent = (string) Str::uuid7();
    $teacher = (string) Str::uuid7();
    $school = membershipSchool($student);
    $other = membershipSchool((string) Str::uuid7());
    ParentLinks::link($parent, $student);
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn () => SchoolStaff::factory()->create([
        'school_id' => $school->id, 'user_id' => $teacher, 'position' => 'Teacher',
    ]));
    $studentFacts = membershipWire('in-school', ['user_id' => $student, 'school_id' => $school->id], $school->id);
    expect($studentFacts->status())->toBe(200, (string) $studentFacts->getContent())
        ->and($studentFacts->json('data.result'))->toBe(['student' => true, 'parent' => false, 'positions' => [], 'homeroom_class_ids' => []])
        ->and(membershipWire('in-school', ['user_id' => $parent, 'school_id' => $school->id], $school->id)->json('data.result.parent'))->toBeTrue()
        ->and(membershipWire('in-school', ['user_id' => $teacher, 'school_id' => $school->id], $school->id)->json('data.result.positions'))->toBe(['teacher'])
        ->and(membershipWire('in-school', ['user_id' => $student, 'school_id' => $other->id], $other->id)->json('data.result.student'))->toBeFalse();
});

it('filters inactive and foreign staff and preserves the existing director subset', function (): void {
    $school = membershipSchool((string) Str::uuid7());
    $other = membershipSchool((string) Str::uuid7());
    $ids = [];
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, &$ids): void {
        foreach (['Teacher', 'Director', 'Admin'] as $position) {
            $ids[$position] = (string) Str::uuid7();
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $ids[$position], 'position' => $position]);
        }
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => (string) Str::uuid7(), 'position' => 'Director', 'is_active' => false, 'fired_at' => '2026-06-01']);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $other->id), fn () => SchoolStaff::factory()->create([
        'school_id' => $other->id, 'user_id' => (string) Str::uuid7(), 'position' => 'Director',
    ]));
    $all = array_values($ids);
    sort($all);
    $directors = [$ids['Director'], $ids['Admin']];
    sort($directors);
    $response = membershipWire('active-staff-user-ids', [], $school->id);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result'))->toBe($all)
        ->and(membershipWire('admin-director-staff-user-ids', [], $school->id)->json('data.result'))->toBe($directors);
});

it('rejects incompatible scopes malformed subjects and a mismatched tenant', function (): void {
    $id = (string) Str::uuid7();
    $school = (string) Str::uuid7();
    expect(membershipWire('in-school', ['user_id' => $id, 'school_id' => (string) Str::uuid7()], $school)->status())->toBe(403)
        ->and(membershipWire('in-school', ['user_id' => $id, 'school_id' => $school], null)->status())->toBe(403)
        ->and(membershipWire('school-ids', ['user_id' => $id], $school)->status())->toBe(403)
        ->and(membershipWire('school-ids', ['user_id' => 'bad-id'], null)->status())->toBe(422)
        ->and(membershipWire('active-staff-user-ids', [], $school, 'identity')->status())->toBe(403);
});

it('enforces the caller operation allowlist', function (): void {
    config()->set('school.wire.credentials.0.operations', ['school.school_membership_reader.school_ids']);
    expect(membershipWire('active-staff-user-ids', [], (string) Str::uuid7())->status())->toBe(403);
});

it('registers a route for every active membership operation', function (): void {
    $manifest = json_decode(file_get_contents(base_path('../../contracts/school/http/v1/operations.json')), true, flags: JSON_THROW_ON_ERROR);
    $operations = array_filter($manifest['operations'], fn (array $op): bool => str_starts_with($op['id'], 'school.school_membership_reader.') && $op['status'] === 'active');
    expect($operations)->toHaveCount(4);
    foreach ($operations as $operation) {
        $request = Request::create($operation['path'], $operation['method']);
        expect(app('router')->getRoutes()->match($request)->uri())->toBe(ltrim($operation['path'], '/'));
    }
});
