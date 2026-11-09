<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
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
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(ServiceTestCase::class, RefreshDatabase::class);

/** Producer boundary of school.enrollment.verify over the real HTTP kernel and PostgreSQL: batched facts of the caller's school. */
const ENROLLMENT_VERIFY_BEARER = 'school-enrollment-verify-test-bearer-1';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'community', 'sha256' => hash('sha256', ENROLLMENT_VERIFY_BEARER), 'testing' => true,
        'operations' => ['school.enrollment.verify']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

/** @param array<string, mixed> $payload */
function enrollmentVerifyWire(array $payload, ?string $school, ?string $bearer = ENROLLMENT_VERIFY_BEARER, string $owner = 'school'): TestResponse
{
    $client = $bearer === null ? test()->flushHeaders() : test()->withToken($bearer);

    return $client->postJson('/internal/v1/enrollment/verify', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'enrollment.verify'],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

/** @return array{school: School, class: SchoolClass, active: string, left: string, leave: string} */
function enrollmentVerifySchool(): array
{
    $school = School::factory()->create();
    $ids = ['active' => (string) Str::uuid7(), 'left' => (string) Str::uuid7(), 'leave' => (string) Str::uuid7()];

    return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $ids): array {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $ids['active'], 'status' => 'active']);
        StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $ids['active'], 'enrolled_at' => '2026-09-01']);
        StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $ids['left'], 'enrolled_at' => '2025-09-01', 'is_active' => false, 'left_at' => '2026-05-31']);
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $ids['leave'], 'status' => 'academic_leave']);

        return ['school' => $school, 'class' => $class, ...$ids];
    });
}

it('verifies a batch of students currently, on a date, in a class and across a period', function (): void {
    $a = enrollmentVerifySchool();
    $school = $a['school']->id;
    $class = $a['class']->id;
    $enrolled = fn (array $payload): array => array_column(enrollmentVerifyWire(['school_id' => $school, 'student_ids' => [$a['active'], $a['left'], $a['leave']], ...$payload], $school)
        ->json('data.result.students'), 'enrolled', 'student_id');

    $current = enrollmentVerifyWire(['school_id' => $school, 'student_ids' => [$a['active'], $a['left'], $a['leave']]], $school);
    expect($current->status())->toBe(200, (string) $current->getContent())
        ->and(array_column($current->json('data.result.students'), 'student_id'))->toBe([$a['active'], $a['left'], $a['leave']])
        ->and($enrolled([]))->toBe([$a['active'] => true, $a['left'] => false, $a['leave'] => true])
        ->and($enrolled(['on_date' => '2026-10-01', 'class_id' => $class]))->toBe([$a['active'] => true, $a['left'] => false, $a['leave'] => false])
        ->and($enrolled(['on_date' => '2026-03-01', 'class_id' => $class]))->toBe([$a['active'] => false, $a['left'] => true, $a['leave'] => false])
        ->and($enrolled(['period' => ['starts_on' => '2026-05-01', 'ends_on' => '2026-05-20']]))->toBe([$a['active'] => false, $a['left'] => true, $a['leave'] => false]);

    $facts = array_column(enrollmentVerifyWire(['school_id' => $school, 'student_ids' => [$a['active'], $a['leave']], 'on_date' => '2026-10-01'], $school)->json('data.result.students'), 'class_ids', 'student_id');
    expect($facts)->toBe([$a['active'] => [$class], $a['leave'] => []]);
});

it('never shows another school: scope mismatch, platform scope, foreign student', function (): void {
    $a = enrollmentVerifySchool();
    $b = enrollmentVerifySchool();
    $mine = $a['school']->id;

    expect(enrollmentVerifyWire(['school_id' => $b['school']->id, 'student_ids' => [$b['active']]], $mine)->status())->toBe(403)
        ->and(enrollmentVerifyWire(['school_id' => $mine, 'student_ids' => [$a['active']]], null)->status())->toBe(403)
        ->and(enrollmentVerifyWire(['school_id' => null, 'student_ids' => [$a['active']]], null)->status())->toBe(403)
        ->and(enrollmentVerifyWire(['school_id' => $mine, 'student_ids' => [$a['active']]], $mine, owner: 'identity')->status())->toBe(403);
    $foreign = enrollmentVerifyWire(['school_id' => $mine, 'student_ids' => [$b['active']], 'on_date' => '2026-10-01', 'class_id' => $b['class']->id], $mine);
    expect($foreign->status())->toBe(200)
        ->and($foreign->json('data.result.students'))->toBe([['student_id' => $b['active'], 'enrolled' => false, 'class_ids' => []]])
        ->and(enrollmentVerifyWire(['school_id' => $mine, 'student_ids' => [$b['active']]], $mine)->json('data.result.students.0.enrolled'))->toBeFalse();
});

it('rejects an invalid payload', function (): void {
    $a = enrollmentVerifySchool();
    $school = $a['school']->id;
    $tooMany = array_map(fn (): string => (string) Str::uuid7(), range(1, 201));

    expect(enrollmentVerifyWire(['school_id' => $school, 'student_ids' => []], $school)->status())->toBe(422)
        ->and(enrollmentVerifyWire(['school_id' => $school, 'student_ids' => $tooMany], $school)->status())->toBe(422)
        ->and(enrollmentVerifyWire(['school_id' => $school, 'student_ids' => ['bad-id']], $school)->status())->toBe(422)
        ->and(enrollmentVerifyWire(['school_id' => $school], $school)->status())->toBe(422)
        ->and(enrollmentVerifyWire(['school_id' => $school, 'student_ids' => [$a['active']], 'on_date' => '2026-13-45'], $school)->status())->toBe(422)
        ->and(enrollmentVerifyWire(['school_id' => $school, 'student_ids' => [$a['active']], 'period' => ['starts_on' => '2026-06-02', 'ends_on' => '2026-06-01']], $school)->status())->toBe(422)
        ->and(enrollmentVerifyWire(['school_id' => $school, 'student_ids' => [$a['active']], 'extra' => true], $school)->status())->toBe(422);
});

it('refuses a missing or unknown bearer', function (): void {
    $a = enrollmentVerifySchool();
    $school = $a['school']->id;
    $payload = ['school_id' => $school, 'student_ids' => [$a['active']]];

    expect(enrollmentVerifyWire($payload, $school, null)->status())->toBe(401)
        ->and(enrollmentVerifyWire($payload, $school, 'an-unknown-bearer-secret-that-is-not-signed')->status())->toBe(401);
});

it('refuses a signed bearer without the operation grant', function (): void {
    $a = enrollmentVerifySchool();
    $school = $a['school']->id;
    $payload = ['school_id' => $school, 'student_ids' => [$a['active']]];
    config()->set('school.wire.credentials.0.operations', ['school.school_audience.is_student_enrolled']);
    expect(enrollmentVerifyWire($payload, $school)->status())->toBe(403);
});

it('registers the owner route of the declared operation', function (): void {
    $manifest = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/school/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
    $operations = array_values(array_filter($manifest['operations'], fn (array $op): bool => $op['id'] === 'school.enrollment.verify'));
    expect($operations)->toHaveCount(1);
    expect(app('router')->getRoutes()->match(Request::create($operations[0]['path'], $operations[0]['method']))->uri())->toBe(ltrim($operations[0]['path'], '/'));
});
