<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\CanonicalAccount;

uses(RefreshDatabase::class);

/** C3.1 producer boundary: school.participants.read — enrolled students (active, academic leave) keyset-paged by id. */
const PARTICIPANTS_BEARER = 'school-participants-read-bearer-0001';

beforeEach(function (): void {
    CanonicalAccount::acceptCanonicalReferences();
    config()->set('school.wire.credentials', [['caller' => 'academy', 'sha256' => hash('sha256', PARTICIPANTS_BEARER), 'testing' => true,
        'operations' => ['school.participants.read']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

function participantsWire(string $school, ?string $scope, ?string $cursor): TestResponse
{
    return test()->withToken(PARTICIPANTS_BEARER)->postJson('/internal/v1/participants/read', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'school', 'owner' => 'school', 'id' => $scope, 'purpose' => 'participants.read'],
        'reason' => null, 'payload' => ['school_id' => $school, 'cursor' => $cursor], 'expected_revision' => null,
    ]);
}

it('pages enrolled students and leaves out those who left and other schools', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    $ids = [];
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, &$ids): void {
        for ($i = 0; $i < 101; $i++) {
            $ids[] = $id = (string) Str::uuid7();
            SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $id, 'status' => $i === 0 ? 'academic_leave' : 'active']);
        }
        SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => (string) Str::uuid7(), 'status' => 'left', 'left_at' => '2026-05-31']);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $other), fn () => SchoolEnrollment::factory()->create(['school_id' => $other, 'student_id' => (string) Str::uuid7(), 'status' => 'active']));
    sort($ids, SORT_STRING);

    $first = participantsWire($school, $school, null);
    expect($first->status())->toBe(200, (string) $first->getContent())
        ->and($first->json('data.result.participant_ids'))->toBe(array_slice($ids, 0, 100))
        ->and($first->json('data.result.next_cursor'))->toBe($ids[99]);
    $second = participantsWire($school, $school, $ids[99]);
    expect($second->json('data.result.participant_ids'))->toBe([$ids[100]])
        ->and($second->json('data.result.next_cursor'))->toBeNull()
        ->and(participantsWire($school, $other, null)->status())->toBe(403);
});
