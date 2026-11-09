<?php

declare(strict_types=1);

use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Database\Factories\OrgRecords;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\SchoolPolicy;

uses(ServiceTestCase::class, CommittedDatabase::class);

/** Producer boundary of school.enrollment.activate over the real HTTP kernel: the named enrollment edge stays the owner of the decision. */
const ENROLLMENT_ACTIVATE_BEARER = 'school-enrollment-activate-bearer-1';

const ENROLLMENT_ACTIVATE_OTHER_BEARER = 'school-enrollment-activate-other-01';

// A wire command must start outside a caller transaction (authorizeCommand): CommittedDatabase commits for real and rebuilds the schema for the next case.
beforeEach(function (): void {
    OwnerRuntimeFixture::connect();
    SchoolPolicy::forEverySchool();
    config()->set('school.wire.credentials', [
        ['caller' => 'public', 'sha256' => hash('sha256', ENROLLMENT_ACTIVATE_BEARER), 'testing' => true, 'operations' => ['school.enrollment.activate']],
        ['caller' => 'community', 'sha256' => hash('sha256', ENROLLMENT_ACTIVATE_OTHER_BEARER), 'testing' => true, 'operations' => ['school.enrollment.verify']],
    ]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

afterEach(function (): void {
    OwnerRuntimeFixture::restore();
});

/**
 * Staff actor and student are canonical Identity accounts of the owner fixture (K1); a second school reuses them.
 *
 * @return array{school: School, class: SchoolClass, student: object, actor: object}
 */
function enrollmentActivateFixture(string $position = 'admin'): array
{
    [$actorId, $studentId] = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
    $school = OrgRecords::school();
    $class = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $actorId, $position): SchoolClass {
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $actorId, 'position' => $position]);
        $year = OrgRecords::year(['school_id' => $school->id]);

        return OrgRecords::schoolClass(['school_id' => $school->id, 'academic_year_id' => $year->id]);
    });

    return ['school' => $school, 'class' => $class, 'student' => (object) ['id' => $studentId], 'actor' => (object) ['id' => $actorId]];
}

/** @param array<string, mixed> $payload */
function enrollmentActivateWire(array $payload, ?string $school, ?string $bearer = ENROLLMENT_ACTIVATE_BEARER, string $type = 'school', ?string $operationId = null, ?string $correlationId = null): TestResponse
{
    $client = $bearer === null ? test()->flushHeaders() : test()->withToken($bearer);

    return $client->postJson('/internal/v1/enrollment/activate', [
        'operation_id' => $operationId ?? (string) Str::uuid7(), 'correlation_id' => $correlationId ?? (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $type, 'owner' => 'school', 'id' => $school, 'purpose' => 'enrollment.activate'],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

/**
 * @param  array{school: School, class: SchoolClass, student: object, actor: object}  $f
 * @return array<string, mixed>
 */
function enrollmentActivatePayload(array $f): array
{
    return [
        'student_id' => $f['student']->id, 'school_id' => $f['school']->id, 'education_form' => 'full_time', 'enrolled_at' => now()->toDateString(),
        'actor_id' => $f['actor']->id, 'class_id' => $f['class']->id,
        'entry_order_id' => app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), fn (): string => EnrollmentOrder::factory()->create(['school_id' => $f['school']->id, 'signed_by' => $f['actor']->id])->id),
    ];
}

it('activates an enrollment through the owner service and answers the enrollment data', function (): void {
    $f = enrollmentActivateFixture();
    $payload = enrollmentActivatePayload($f);

    $response = enrollmentActivateWire($payload, $f['school']->id);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result'))->toMatchArray(['student_id' => $f['student']->id, 'school_id' => $f['school']->id, 'education_form' => 'full_time', 'entry_basis' => 'initial', 'enrolled_at' => $payload['enrolled_at']])
        ->and($response->json('data.result.class_enrollment_id'))->toBeString();
    $stored = app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), fn () => SchoolEnrollment::query()->find($response->json('data.result.enrollment_id')));
    expect($stored?->student_id)->toBe($f['student']->id);
});

it('keeps the owner decision: a second active episode is rejected and nothing is written twice', function (): void {
    $f = enrollmentActivateFixture();
    expect(enrollmentActivateWire(enrollmentActivatePayload($f), $f['school']->id)->status())->toBe(200);

    $again = enrollmentActivateWire(enrollmentActivatePayload($f), $f['school']->id);
    expect($again->status())->toBeIn([409, 422], (string) $again->getContent())
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), fn (): int => SchoolEnrollment::query()->where('student_id', $f['student']->id)->count()))->toBe(1);
});

it('replays the same operation_id with the same payload once: same result, no second owner write and no extra outbox row', function (): void {
    $f = enrollmentActivateFixture();
    $payload = enrollmentActivatePayload($f);
    [$operation, $correlation] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $school = new TenantKey('school', $f['school']->id);
    $writes = fn (): array => app(TenantContext::class)->runFor($school, fn (): array => [
        SchoolEnrollment::query()->where('student_id', $f['student']->id)->count(), DB::table('carrier_outbox')->count(),
    ]);

    $first = enrollmentActivateWire($payload, $f['school']->id, operationId: $operation, correlationId: $correlation);
    expect($first->status())->toBe(200, (string) $first->getContent());
    $afterFirst = $writes();
    expect($afterFirst[0])->toBe(1);

    $replay = enrollmentActivateWire($payload, $f['school']->id, operationId: $operation, correlationId: $correlation);
    expect($replay->status())->toBe(200, (string) $replay->getContent())
        ->and($replay->headers->get('Edufy-Idempotent-Replay'))->toBe('true')
        ->and($replay->json('data.result'))->toEqual($first->json('data.result'))
        ->and($writes())->toBe($afterFirst);

    $changed = enrollmentActivateWire(['education_form' => 'family'] + $payload, $f['school']->id, operationId: $operation, correlationId: $correlation);
    expect($changed->status())->toBe(409, (string) $changed->getContent())
        ->and($changed->json('error.code') ?? $changed->json('code'))->toBe('idempotency_conflict')
        ->and($writes())->toBe($afterFirst);
});

it('refuses a same-id replay after the acting user lost the local staff authority: no stored success disclosed, no new effect', function (): void {
    $f = enrollmentActivateFixture();
    $payload = enrollmentActivatePayload($f);
    [$operation, $correlation] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $school = new TenantKey('school', $f['school']->id);
    $count = fn (): array => app(TenantContext::class)->runFor($school, fn (): array => [SchoolEnrollment::query()->count(), DB::table('carrier_outbox')->count()]);

    $first = enrollmentActivateWire($payload, $f['school']->id, operationId: $operation, correlationId: $correlation);
    expect($first->status())->toBe(200, (string) $first->getContent());
    $afterFirst = $count();
    app(TenantContext::class)->runFor($school, fn () => SchoolStaff::query()->where('user_id', $f['actor']->id)->update(['is_active' => false, 'fired_at' => now()->toDateString()]));

    $replay = enrollmentActivateWire($payload, $f['school']->id, operationId: $operation, correlationId: $correlation);
    expect($replay->status())->toBe(403, (string) $replay->getContent())
        ->and($replay->headers->get('Edufy-Idempotent-Replay'))->toBeNull()
        ->and($replay->json('data'))->toBeNull()
        ->and($count())->toBe($afterFirst);
});

it('keeps the current CanEnrollStudent denial for an actor without admin or secretary and writes nothing', function (): void {
    $f = enrollmentActivateFixture('teacher');
    $denied = enrollmentActivateWire(enrollmentActivatePayload($f), $f['school']->id);

    expect($denied->status())->toBeIn([403, 409, 422], (string) $denied->getContent())
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), fn (): int => SchoolEnrollment::query()->count()))->toBe(0);
});

it('refuses a foreign school scope, platform scope, malformed payload, missing bearer and an operation the caller lacks', function (): void {
    $f = enrollmentActivateFixture();
    $other = enrollmentActivateFixture();
    $payload = enrollmentActivatePayload($f);

    expect(enrollmentActivateWire($payload, $other['school']->id)->status())->toBe(403)
        ->and(enrollmentActivateWire($payload, null, type: 'platform')->status())->toBe(403)
        ->and(enrollmentActivateWire(['student_id' => 'x'] + $payload, $f['school']->id)->status())->toBe(422)
        ->and(enrollmentActivateWire(['enrolled_at' => '12.10.2026'] + $payload, $f['school']->id)->status())->toBe(422)
        ->and(enrollmentActivateWire($payload, $f['school']->id, bearer: null)->status())->toBe(401)
        ->and(enrollmentActivateWire($payload, $f['school']->id, bearer: ENROLLMENT_ACTIVATE_OTHER_BEARER)->status())->toBe(403)
        ->and(app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), fn (): int => SchoolEnrollment::query()->count()))->toBe(0);
});
