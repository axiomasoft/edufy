<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Testing\DoubleServer;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use Identity\Infrastructure\Composition\UnavailableSchoolMembershipReader;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(ServiceTestCase::class);

const IDENTITY_MEMBERSHIP_BEARER = 'identity-membership-test-bearer-secret-01';

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->school = (string) Str::uuid7();
    $this->user = (string) Str::uuid7();
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'identity',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/identity-membership-'.bin2hex(random_bytes(4)), $autoload))->start();
    $endpoint = $this->double->endpoint();
    putenv('IDENTITY_SCHOOL_URL='.$endpoint->baseUrl);
    putenv('IDENTITY_SCHOOL_CREDENTIAL='.substr($endpoint->authorization(), 7));
    app()->forgetInstance(SchoolMembershipReader::class);
    config()->set('identity.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', IDENTITY_MEMBERSHIP_BEARER), 'testing' => true,
        'operations' => ['identity.school_membership_reader.school_ids', 'identity.school_membership_reader.in_school',
            'identity.school_membership_reader.active_staff_user_ids', 'identity.school_membership_reader.admin_director_staff_user_ids']]]);
    app()->forgetInstance(WireKernel::class);
});

afterEach(function (): void {
    $this->double->stop();
    putenv('IDENTITY_SCHOOL_URL');
    putenv('IDENTITY_SCHOOL_CREDENTIAL');
});

function identityMembershipWire(string $method, array $payload, ?string $school, string $owner = 'identity'): TestResponse
{
    return test()->withToken(IDENTITY_MEMBERSHIP_BEARER)->postJson('/internal/v1/school-membership-reader/'.$method, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'membership.read'],
        'reason' => null, 'payload' => (object) $payload,
    ]);
}

it('binds the configured School adapter and serves its existing facts through the Identity facade', function (): void {
    $facts = ['student' => true, 'parent' => false, 'positions' => ['teacher'], 'homeroom_class_ids' => []];
    $this->double->plan([
        'school.school_membership_reader.school_ids' => ['scenario' => 'success', 'data' => ['result' => [$this->school]]],
        'school.school_membership_reader.in_school' => ['scenario' => 'success', 'data' => ['result' => $facts]],
        'school.school_membership_reader.active_staff_user_ids' => ['scenario' => 'success', 'data' => ['result' => [$this->user]]],
        'school.school_membership_reader.admin_director_staff_user_ids' => ['scenario' => 'success', 'data' => ['result' => []]],
    ]);
    $reader = app(SchoolMembershipReader::class);
    expect($reader)->toBeInstanceOf(HttpSchoolMembershipReader::class)
        ->and($reader->schoolIds($this->user))->toBe([$this->school]);
    $direct = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => $reader->inSchool($this->user, $this->school));
    expect($direct->student)->toBeTrue();
    $response = identityMembershipWire('in-school', ['user_id' => $this->user, 'school_id' => $this->school], $this->school);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result'))->toBe($facts)
        ->and(identityMembershipWire('school-ids', ['user_id' => $this->user], null)->json('data.result'))->toBe([$this->school])
        ->and(identityMembershipWire('active-staff-user-ids', [], $this->school)->json('data.result'))->toBe([$this->user])
        ->and(identityMembershipWire('admin-director-staff-user-ids', [], $this->school)->json('data.result'))->toBe([]);
});

it('preserves an answered empty selector and no-membership facts', function (): void {
    $facts = ['student' => false, 'parent' => false, 'positions' => [], 'homeroom_class_ids' => []];
    $this->double->plan([
        'school.school_membership_reader.school_ids' => ['scenario' => 'success', 'data' => ['result' => []]],
        'school.school_membership_reader.in_school' => ['scenario' => 'success', 'data' => ['result' => $facts]],
    ]);
    expect(identityMembershipWire('school-ids', ['user_id' => $this->user], null)->json('data.result'))->toBe([])
        ->and(identityMembershipWire('in-school', ['user_id' => $this->user, 'school_id' => $this->school], $this->school)->json('data.result'))->toBe($facts);
});

it('does not turn an unanswered School read into membership absence', function (string $scenario): void {
    $this->double->plan(['school.school_membership_reader.school_ids' => ['scenario' => $scenario]]);
    expect(fn () => app(SchoolMembershipReader::class)->schoolIds($this->user))->toThrow(CapabilityUnavailable::class);
    expect(identityMembershipWire('school-ids', ['user_id' => $this->user], null)->status())->toBe(503);
})->with(['reject', 'unavailable']);

it('rejects malformed typed owner facts', function (): void {
    $this->double->plan(['school.school_membership_reader.in_school' => ['scenario' => 'success', 'data' => ['result' => [
        'student' => true, 'parent' => false, 'positions' => [123], 'homeroom_class_ids' => [],
    ]]]]);
    expect(identityMembershipWire('in-school', ['user_id' => $this->user, 'school_id' => $this->school], $this->school)->status())->toBe(503);
});

it('rejects scope and tenant mismatches and invalid user references', function (): void {
    expect(identityMembershipWire('school-ids', ['user_id' => $this->user], $this->school)->status())->toBe(403)
        ->and(identityMembershipWire('in-school', ['user_id' => $this->user, 'school_id' => $this->school], null)->status())->toBe(403)
        ->and(identityMembershipWire('in-school', ['user_id' => $this->user, 'school_id' => (string) Str::uuid7()], $this->school)->status())->toBe(403)
        ->and(identityMembershipWire('active-staff-user-ids', [], $this->school, 'school')->status())->toBe(403)
        ->and(identityMembershipWire('school-ids', ['user_id' => 'invalid'], null)->status())->toBe(422);
});

it('keeps unconfigured transport unavailable and requires a school for staff reads', function (): void {
    expect(fn () => app(SchoolMembershipReader::class)->activeStaffUserIds())->toThrow(LogicException::class);
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        expect(fn () => app(SchoolMembershipReader::class)->activeStaffUserIds())->toThrow(CapabilityUnavailable::class);
    });
    putenv('IDENTITY_SCHOOL_URL');
    putenv('IDENTITY_SCHOOL_CREDENTIAL');
    app()->forgetInstance(SchoolMembershipReader::class);
    expect(app(SchoolMembershipReader::class))->toBeInstanceOf(UnavailableSchoolMembershipReader::class)
        ->and(fn () => app(SchoolMembershipReader::class)->schoolIds($this->user))->toThrow(CapabilityUnavailable::class);
});

it('enforces the Identity caller allowlist before serving the facade', function (): void {
    config()->set('identity.wire.credentials.0.operations', ['identity.school_membership_reader.school_ids']);
    expect(identityMembershipWire('active-staff-user-ids', [], $this->school)->status())->toBe(403);
});
