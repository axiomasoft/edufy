<?php

declare(strict_types=1);

use Contingent\Domain\Models\EnrollmentOrder;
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

const ENROLLMENT_CONTOUR_BEARER = 'school-enrollment-contour-bearer-1';

beforeEach(function (): void {
    OwnerRuntimeFixture::connect();
    SchoolPolicy::forEverySchool();
    config()->set('school.wire.credentials', [
        ['caller' => 'public', 'sha256' => hash('sha256', ENROLLMENT_CONTOUR_BEARER), 'testing' => true, 'operations' => ['school.enrollment.activate']],
    ]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

afterEach(function (): void {
    OwnerRuntimeFixture::restore();
});

/**
 * @return array{school: School, class: SchoolClass, student: object, actor: object}
 */
function enrollmentContourFixture(string $position = 'admin'): array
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
function enrollmentContourWire(array $payload, string $school, ?string $operationId = null, ?string $correlationId = null): TestResponse
{
    return test()->withToken(ENROLLMENT_CONTOUR_BEARER)->postJson('/internal/v1/enrollment/activate', [
        'operation_id' => $operationId ?? (string) Str::uuid7(),
        'correlation_id' => $correlationId ?? (string) Str::uuid7(),
        'causation_id' => null,
        'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'enrollment.activate'],
        'reason' => null,
        'payload' => $payload,
        'expected_revision' => null,
    ]);
}

/**
 * @param  array{school: School, class: SchoolClass, student: object, actor: object}  $fixture
 * @return array<string, mixed>
 */
function enrollmentContourPayload(array $fixture): array
{
    return [
        'student_id' => $fixture['student']->id,
        'school_id' => $fixture['school']->id,
        'education_form' => 'full_time',
        'enrolled_at' => now()->toDateString(),
        'actor_id' => $fixture['actor']->id,
        'class_id' => $fixture['class']->id,
        'entry_order_id' => app(TenantContext::class)->runFor(
            new TenantKey('school', $fixture['school']->id),
            fn (): string => EnrollmentOrder::factory()->create(['school_id' => $fixture['school']->id, 'signed_by' => $fixture['actor']->id])->id,
        ),
    ];
}

/** @return list<array<string, mixed>> */
function enrollmentContourEvents(string $schoolId): array
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function (): array {
        return DB::table('carrier_outbox')->where('name', 'contingent.enrollment.activated')->orderBy('id')->get()
            ->map(function (object $row): array {
                $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($payload)) {
                    throw new LogicException('Enrollment event payload must be an object.');
                }
                ksort($payload);

                return ['schema_version' => (int) $row->schema_version, 'payload' => $payload];
            })->all();
    });
}

it('publishes one contract event for a successful school.enrollment.activate', function (): void {
    $fixture = enrollmentContourFixture();
    $payload = enrollmentContourPayload($fixture);

    $response = enrollmentContourWire($payload, $fixture['school']->id);

    expect($response->status())->toBe(200, (string) $response->getContent());
    $enrollmentId = $response->json('data.result.enrollment_id');
    $events = enrollmentContourEvents($fixture['school']->id);
    $payload = [
        'enrollment_id' => $enrollmentId,
        'student_id' => $fixture['student']->id,
        'education_form' => 'full_time',
        'entry_basis' => 'initial',
        'class_enrollment_id' => $response->json('data.result.class_enrollment_id'),
    ];
    ksort($payload);
    expect($events)->toHaveCount(1)
        ->and($events[0]['schema_version'])->toBe(1)
        ->and($events[0]['payload'])->toBe($payload);
});

it('does not publish the enrollment event when the actor is not an admin or secretary', function (): void {
    $fixture = enrollmentContourFixture('teacher');

    $response = enrollmentContourWire(enrollmentContourPayload($fixture), $fixture['school']->id);

    expect($response->status())->not->toBe(200)
        ->and(enrollmentContourEvents($fixture['school']->id))->toBe([]);
});

it('keeps a single enrollment event when the same operation is replayed', function (): void {
    $fixture = enrollmentContourFixture();
    $payload = enrollmentContourPayload($fixture);
    [$operation, $correlation] = [(string) Str::uuid7(), (string) Str::uuid7()];

    $first = enrollmentContourWire($payload, $fixture['school']->id, $operation, $correlation);
    expect($first->status())->toBe(200, (string) $first->getContent());
    $replay = enrollmentContourWire($payload, $fixture['school']->id, $operation, $correlation);

    expect($replay->status())->toBe(200, (string) $replay->getContent())
        ->and($replay->headers->get('Edufy-Idempotent-Replay'))->toBe('true')
        ->and($replay->json('data.result'))->toEqual($first->json('data.result'))
        ->and(enrollmentContourEvents($fixture['school']->id))->toHaveCount(1);
});
