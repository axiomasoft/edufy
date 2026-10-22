<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Testing\DoubleServer;
use Identity\Application\Ports\School\SchoolMembershipReader;
use Identity\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use Illuminate\Support\Str;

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

function identityMembershipPlan(array $memberships): void
{
    test()->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => [
        'actor_id' => test()->user, 'memberships' => $memberships, 'roles' => [], 'decision_version' => 'v1:current',
    ]]]]);
}

it('binds the configured School actor-context adapter to the private selector port', function (): void {
    identityMembershipPlan([[
        'school_id' => $this->school, 'student' => true, 'parent' => false, 'staff' => true, 'staff_verified' => true,
        'positions' => ['teacher'], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
    ]]);
    $reader = app(SchoolMembershipReader::class);
    expect($reader)->toBeInstanceOf(HttpSchoolMembershipReader::class)
        ->and($reader->schoolIds($this->user))->toBe([$this->school]);
});

it('preserves an answered empty selector and no-membership facts', function (): void {
    identityMembershipPlan([]);
    expect(app(SchoolMembershipReader::class)->schoolIds($this->user))->toBe([]);
});

it('does not turn an unanswered School read into membership absence', function (string $scenario): void {
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => $scenario]]);
    expect(fn () => app(SchoolMembershipReader::class)->schoolIds($this->user))->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'unavailable']);

it('rejects malformed typed owner facts', function (): void {
    identityMembershipPlan([[
        'school_id' => $this->school, 'student' => true, 'parent' => false, 'staff' => true, 'staff_verified' => false,
        'positions' => [123], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
    ]]);
    expect(fn () => app(SchoolMembershipReader::class)->schoolIds($this->user))->toThrow(CapabilityUnavailable::class);
});

it('rejects invalid user references', function (): void {
    expect(fn () => app(SchoolMembershipReader::class)->schoolIds('invalid'))->toThrow(CapabilityUnavailable::class);
});

it('keeps unconfigured transport unavailable', function (): void {
    putenv('IDENTITY_SCHOOL_URL');
    putenv('IDENTITY_SCHOOL_CREDENTIAL');
    app()->forgetInstance(SchoolMembershipReader::class);
    expect(app(SchoolMembershipReader::class))->toBeInstanceOf(HttpSchoolMembershipReader::class)
        ->and(fn () => app(SchoolMembershipReader::class)->schoolIds($this->user))->toThrow(CapabilityUnavailable::class);
});

it('never serves any removed membership facade even to a previously allowed caller', function (string $method): void {
    $payload = match ($method) {
        'school-ids' => ['user_id' => $this->user],
        'in-school' => ['user_id' => $this->user, 'school_id' => $this->school],
        default => [],
    };
    $response = $this->withToken(IDENTITY_MEMBERSHIP_BEARER)->postJson('/internal/v1/school-membership-reader/'.$method, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $method === 'school-ids' ? 'platform' : 'school', 'owner' => 'identity',
            'id' => $method === 'school-ids' ? null : $this->school, 'purpose' => 'membership.read'],
        'reason' => null, 'payload' => (object) $payload,
    ]);
    // The retired facade has no route, declaration or handler.
    expect($response->status())->toBe(404)->and($response->json('data'))->toBeNull();
})->with(['school-ids', 'in-school', 'active-staff-user-ids', 'admin-director-staff-user-ids']);
