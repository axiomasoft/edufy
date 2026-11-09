<?php

declare(strict_types=1);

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
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(ServiceTestCase::class, RefreshDatabase::class);

/** Producer boundary of school.structure.read over the real HTTP kernel and PostgreSQL: the structure of the caller's school only. */
const STRUCTURE_READ_BEARER = 'school-structure-read-test-bearer-0001';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'community', 'sha256' => hash('sha256', STRUCTURE_READ_BEARER), 'testing' => true,
        'operations' => ['school.structure.read']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

/** @param array<string, mixed> $payload */
function structureReadWire(array $payload, ?string $school, ?string $bearer = STRUCTURE_READ_BEARER, string $owner = 'school'): TestResponse
{
    $client = $bearer === null ? test()->flushHeaders() : test()->withToken($bearer);

    return $client->postJson('/internal/v1/structure/read', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'structure.read'],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

/** @return array{school: School, year: AcademicYear, next: AcademicYear, small: SchoolClass, big: SchoolClass} */
function structureReadSchool(): array
{
    $school = School::factory()->create();

    return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): array {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $next = AcademicYear::factory()->create(['school_id' => $school->id, 'name' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-05-31']);
        $small = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'grade' => 5]);
        $big = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'grade' => 9]);
        SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'grade' => 11, 'is_active' => false]);

        return ['school' => $school, 'year' => $year, 'next' => $next, 'small' => $small, 'big' => $big];
    });
}

it('reads the school, classes, academic year and highest active grade of its own school', function (): void {
    $a = structureReadSchool();
    $school = $a['school']->id;
    $response = structureReadWire([
        'school_id' => $school, 'class_ids' => [$a['small']->id, $a['big']->id], 'academic_year_id' => $a['year']->id,
        'include' => ['school', 'classes', 'academic_year', 'max_active_grade'],
    ], $school);

    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result.school'))->toBe(['id' => $school, 'timezone' => 'Europe/Moscow', 'is_active' => true, 'country_id' => null, 'region_id' => null])
        ->and($response->json('data.result.classes'))->toBe([
            ['id' => $a['small']->id, 'school_id' => $school, 'academic_year_id' => $a['year']->id, 'grade' => 5, 'is_active' => true, 'year_is_current' => true],
            ['id' => $a['big']->id, 'school_id' => $school, 'academic_year_id' => $a['year']->id, 'grade' => 9, 'is_active' => true, 'year_is_current' => true],
        ])
        ->and($response->json('data.result.academic_year'))->toBe(['id' => $a['year']->id, 'next_academic_year_id' => $a['next']->id])
        ->and($response->json('data.result.max_active_grade'))->toBe(9);

    $only = structureReadWire(['school_id' => $school, 'include' => ['max_active_grade']], $school);
    expect($only->json('data.result'))->toBe(['school' => null, 'classes' => [], 'academic_year' => null, 'max_active_grade' => 9]);
});

it('never shows another school: scope mismatch, platform scope, foreign class and year', function (): void {
    $a = structureReadSchool();
    $b = structureReadSchool();
    $mine = $a['school']->id;

    expect(structureReadWire(['school_id' => $b['school']->id], $mine)->status())->toBe(403)
        ->and(structureReadWire(['school_id' => $mine], null)->status())->toBe(403)
        ->and(structureReadWire(['school_id' => null], null)->status())->toBe(403)
        ->and(structureReadWire(['school_id' => $mine], $mine, owner: 'identity')->status())->toBe(403);
    $foreign = structureReadWire(['school_id' => $mine, 'class_ids' => [$b['small']->id], 'academic_year_id' => $b['year']->id, 'include' => ['classes', 'academic_year']], $mine);
    expect($foreign->status())->toBe(200)
        ->and($foreign->json('data.result.classes'))->toBe([])
        ->and($foreign->json('data.result.academic_year.next_academic_year_id'))->toBeNull();
});

it('rejects an invalid payload', function (): void {
    $school = structureReadSchool()['school']->id;
    $tooMany = array_map(fn (): string => (string) Str::uuid7(), range(1, 201));

    expect(structureReadWire(['school_id' => 'not-a-uuid'], $school)->status())->toBe(422)
        ->and(structureReadWire([], $school)->status())->toBe(422)
        ->and(structureReadWire(['school_id' => $school, 'class_ids' => ['bad-id']], $school)->status())->toBe(422)
        ->and(structureReadWire(['school_id' => $school, 'class_ids' => $tooMany], $school)->status())->toBe(422)
        ->and(structureReadWire(['school_id' => $school, 'include' => ['members']], $school)->status())->toBe(422)
        ->and(structureReadWire(['school_id' => $school, 'academic_year_id' => 'bad-id'], $school)->status())->toBe(422)
        ->and(structureReadWire(['school_id' => $school, 'extra' => 1], $school)->status())->toBe(422);
});

it('refuses a missing or unknown bearer', function (): void {
    $school = structureReadSchool()['school']->id;

    expect(structureReadWire(['school_id' => $school], $school, null)->status())->toBe(401)
        ->and(structureReadWire(['school_id' => $school], $school, 'an-unknown-bearer-secret-that-is-not-signed')->status())->toBe(401);
});

it('refuses a signed bearer without the operation grant', function (): void {
    $school = structureReadSchool()['school']->id;
    config()->set('school.wire.credentials.0.operations', ['school.school_reader.get']);
    expect(structureReadWire(['school_id' => $school], $school)->status())->toBe(403);
});

it('registers the owner route of the declared operation', function (): void {
    $manifest = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/school/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
    $operations = array_values(array_filter($manifest['operations'], fn (array $op): bool => $op['id'] === 'school.structure.read'));
    expect($operations)->toHaveCount(1);
    expect(app('router')->getRoutes()->match(Request::create($operations[0]['path'], $operations[0]['method']))->uri())->toBe(ltrim($operations[0]['path'], '/'));
});
