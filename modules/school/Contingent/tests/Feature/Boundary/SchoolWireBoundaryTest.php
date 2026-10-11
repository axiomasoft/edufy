<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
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

/**
 * C1.1 producer boundary of the school service over the real HTTP kernel: the selected endpoints for existing use
 * cases (school.school_reader.get for academy, school.platform_ban_staff_membership.* for moderation). Component
 * result only; the consumers switch their adapters in their own iterations.
 */
const SCHOOL_WIRE_BEARER = 'school-wire-test-bearer-secret-0001';

beforeEach(function (): void {
    CanonicalAccount::acceptCanonicalReferences();
    config()->set('school.wire.credentials', [
        ['caller' => 'academy', 'sha256' => hash('sha256', SCHOOL_WIRE_BEARER), 'operations' => ['school.school_reader.get'], 'testing' => true],
        ['caller' => 'moderation', 'sha256' => hash('sha256', SCHOOL_WIRE_BEARER.'-moderation'), 'testing' => true, 'operations' => [
            'school.platform_ban_staff_membership.deactivate_all_for_user', 'school.platform_ban_staff_membership.deactivate_for_school',
            'school.platform_ban_staff_membership.restore_all_for_user', 'school.platform_ban_staff_membership.restore_for_school']],
    ]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

/** @param array<string, mixed> $payload */
function schoolWire(string $path, array $payload, ?string $school, ?string $bearer = SCHOOL_WIRE_BEARER): TestResponse
{
    $client = $bearer === null ? test()->flushHeaders() : test()->withToken($bearer);

    return $client->postJson('/internal/v1/'.$path, [
        'operation_id' => (string) Str::uuid7(),
        'correlation_id' => (string) Str::uuid7(),
        'causation_id' => null,
        'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school, 'purpose' => str_replace(['-', '/'], ['_', '.'], $path)],
        'reason' => null,
        'payload' => $payload,
        'expected_revision' => null,
    ]);
}

it('serves school_reader.get in the school scope and refuses a foreign school, a missing credential and other callers', function (): void {
    $school = School::factory()->create();
    $other = School::factory()->create();

    $ok = schoolWire('school-reader/get', ['school_id' => $school->id], $school->id);
    expect($ok->status())->toBe(200, (string) $ok->getContent())
        ->and($ok->json('data.result.id'))->toBe($school->id)
        ->and($ok->json('data.result.is_active'))->toBeBool();

    $leak = schoolWire('school-reader/get', ['school_id' => $other->id], $school->id);
    expect($leak->status())->toBe(403)->and($leak->json('code'))->toBe('forbidden');

    $anonymous = schoolWire('school-reader/get', ['school_id' => $school->id], $school->id, null);
    expect($anonymous->status())->toBe(401);

    $wrongCaller = schoolWire('school-reader/get', ['school_id' => $school->id], $school->id, SCHOOL_WIRE_BEARER.'-moderation');
    expect($wrongCaller->status())->toBe(403);
});

it('deactivates and restores a staff membership of one school only, and keeps all-schools calls platform-scoped', function (): void {
    $user = (string) Str::uuid7();
    $school = School::factory()->create();
    $other = School::factory()->create();
    $tenant = app(TenantContext::class);
    foreach ([$school, $other] as $each) {
        $tenant->runFor(new TenantKey('school', $each->id), fn () => SchoolStaff::factory()->create(['school_id' => $each->id, 'user_id' => $user]));
    }
    $active = fn (School $each): bool => $tenant->runFor(new TenantKey('school', $each->id), fn (): bool => (bool) SchoolStaff::query()->where('user_id', $user)->value('is_active'));
    $moderation = SCHOOL_WIRE_BEARER.'-moderation';

    $done = schoolWire('platform-ban-staff-membership/deactivate-for-school', ['user_id' => $user, 'school_id' => $school->id], $school->id, $moderation);
    expect($done->status())->toBe(200, (string) $done->getContent())->and($active($school))->toBeFalse()->and($active($other))->toBeTrue();

    $cross = schoolWire('platform-ban-staff-membership/restore-for-school', ['user_id' => $user, 'school_id' => $school->id], $other->id, $moderation);
    expect($cross->status())->toBe(403)->and($active($school))->toBeFalse();

    $schoolScoped = schoolWire('platform-ban-staff-membership/deactivate-all-for-user', ['user_id' => $user], $school->id, $moderation);
    expect($schoolScoped->status())->toBe(403)->and($active($other))->toBeTrue();

    $restored = schoolWire('platform-ban-staff-membership/restore-for-school', ['user_id' => $user, 'school_id' => $school->id], $school->id, $moderation);
    expect($restored->status())->toBe(200, (string) $restored->getContent())->and($active($school))->toBeTrue();
});
