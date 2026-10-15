<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Application\Ports\Identity\SchoolPermissionReader;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\ParentLinks;

uses(ServiceTestCase::class, RefreshDatabase::class);

const PERMISSION_BEARER = 'school-permission-test-bearer-secret-01';

beforeEach(function (): void {
    config()->set('school.wire.credentials', [['caller' => 'identity', 'sha256' => hash('sha256', PERMISSION_BEARER), 'testing' => true,
        'operations' => ['school.school_permission_reader.role_for', 'school.school_permission_reader.actor_ids_for']]]);
    app()->forgetInstance(WireKernel::class);
    ParentLinks::current();
    $this->school = School::factory()->create()->id;
    $this->staff = [];
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        foreach (['Admin', 'Director', 'Teacher', 'inactive'] as $position) {
            $this->staff[$position] = (string) Str::uuid7();
            SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->staff[$position],
                'position' => $position === 'inactive' ? 'Director' : $position,
                'is_active' => $position !== 'inactive', 'fired_at' => $position === 'inactive' ? '2026-06-01' : null]);
        }
    });
});

function permissionWire(string $method, array $payload, ?string $school, string $owner = 'school'): TestResponse
{
    return test()->withToken(PERMISSION_BEARER)->postJson('/internal/v1/school-permission-reader/'.$method, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'permission.read'],
        'reason' => null, 'payload' => $payload,
    ]);
}

it('serves existing native granting roles and recipient facts without adding permissions', function (): void {
    $native = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(SchoolPermissionReader::class)
        ->roleFor($this->staff['Director'], 'app.contingent.vetting.review'));
    expect($native)->toBe('director');
    $payload = ['actor_id' => $this->staff['Admin'], 'permission' => 'app.contingent.vetting.review'];
    $response = permissionWire('role-for', $payload, $this->school);
    $expected = [$this->staff['Admin'], $this->staff['Director']];
    sort($expected);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result'))->toBe('school-admin')
        ->and(permissionWire('actor-ids-for', ['permission' => $payload['permission']], $this->school)->json('data.result'))->toBe($expected)
        ->and(permissionWire('role-for', ['actor_id' => $this->staff['Teacher'], 'permission' => $payload['permission']], $this->school)->json('data.result'))->toBeNull();
});

it('denies inactive foreign and unknown actors and unknown or non-app permissions', function (): void {
    $other = School::factory()->create()->id;
    $foreign = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $other), fn () => SchoolStaff::factory()->create([
        'school_id' => $other, 'user_id' => $foreign, 'position' => 'Director',
    ]));
    foreach ([$this->staff['inactive'], $foreign, (string) Str::uuid7()] as $actor) {
        $response = permissionWire('role-for', ['actor_id' => $actor, 'permission' => 'app.contingent.vetting.review'], $this->school);
        expect($response->status())->toBe(200)->and($response->json('data.result'))->toBeNull();
    }
    foreach (['admin.accounts.merge', 'app.unknown.permission'] as $permission) {
        expect(permissionWire('role-for', ['actor_id' => $this->staff['Admin'], 'permission' => $permission], $this->school)->json('data.result'))->toBeNull()
            ->and(permissionWire('actor-ids-for', ['permission' => $permission], $this->school)->json('data.result'))->toBe([]);
    }
});

it('requires an explicit owner school scope and a valid actor reference', function (): void {
    $payload = ['actor_id' => $this->staff['Admin'], 'permission' => 'app.contingent.vetting.review'];
    expect(permissionWire('role-for', $payload, null)->status())->toBe(403)
        ->and(permissionWire('role-for', $payload, $this->school, 'identity')->status())->toBe(403)
        ->and(permissionWire('role-for', array_replace($payload, ['actor_id' => 'invalid']), $this->school)->status())->toBe(422)
        ->and(permissionWire('role-for', $payload + ['school_id' => (string) Str::uuid7()], $this->school)->status())->toBe(422);
});

it('enforces the caller operation allowlist', function (): void {
    config()->set('school.wire.credentials.0.operations', ['school.school_permission_reader.role_for']);
    expect(permissionWire('actor-ids-for', ['permission' => 'app.contingent.vetting.review'], $this->school)->status())->toBe(403);
});

it('routes both active permission queries', function (): void {
    $manifest = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/school/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
    $operations = array_filter($manifest['operations'], fn (array $op): bool => str_starts_with($op['id'], 'school.school_permission_reader.') && $op['status'] === 'active');
    expect($operations)->toHaveCount(2);
    foreach ($operations as $operation) {
        expect(app('router')->getRoutes()->match(Request::create($operation['path'], $operation['method']))->uri())->toBe(ltrim($operation['path'], '/'));
    }
});
