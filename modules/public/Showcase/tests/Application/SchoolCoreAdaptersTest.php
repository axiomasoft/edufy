<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Showcase\Application\Ports\School\EnrollmentService;
use Showcase\Application\Ports\School\SchoolMembershipReader;
use Showcase\Infrastructure\Clients\School\HttpEnrollmentService;
use Showcase\Infrastructure\Clients\School\HttpSchoolMembershipReader;

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'public',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/showcase-membership-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->history = [];
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($this->history));
    $this->tenant = app(TenantContext::class);
    $this->reader = new HttpSchoolMembershipReader(new WireClient($catalog, $this->double->endpoint(),
        budgets: ['default' => 1.0], http: new Client(['handler' => $stack])), $this->tenant);
    $this->school = '01920000-0000-7000-8000-000000000501';
    $this->actor = '01920000-0000-7000-8000-000000000502';
    $this->classId = '01920000-0000-7000-8000-000000000503';
    $this->foreign = '01920000-0000-7000-8000-000000000504';
    $this->membership = [
        'school_id' => $this->school, 'student' => true, 'parent' => true, 'staff' => true, 'staff_verified' => false,
        'positions' => ['secretary', 'teacher'], 'homeroom_class_ids' => [$this->classId], 'teaching_class_ids' => [$this->classId],
    ];
    $this->facts = ['actor_id' => $this->actor, 'memberships' => [$this->membership], 'roles' => [], 'decision_version' => 'v1:first'];
    $this->plan = function (array $facts): void {
        $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    };
    $this->read = fn () => $this->tenant->runFor(new TenantKey('school', $this->school),
        fn () => $this->reader->inSchool($this->actor, $this->school));
    $this->savedSchoolEnv = [
        'PUBLIC_SCHOOL_URL' => getenv('PUBLIC_SCHOOL_URL'),
        'PUBLIC_SCHOOL_CREDENTIAL' => getenv('PUBLIC_SCHOOL_CREDENTIAL'),
    ];
});

afterEach(function (): void {
    $this->double->stop();
    foreach ($this->savedSchoolEnv as $name => $value) {
        putenv($value === false ? $name : $name.'='.$value);
    }
});

it('maps school actor facts through the real wire contract double with the exact school and purpose', function (): void {
    ($this->plan)($this->facts);
    $data = ($this->read)();
    expect($data->student)->toBeTrue()->and($data->parent)->toBeTrue()
        ->and($data->positions)->toBe(['secretary', 'teacher'])
        ->and($data->homeroomClassIds)->toBe([$this->classId])->and($data->hasMembership())->toBeTrue()
        ->and($this->history)->toHaveCount(1);
    $request = $this->history[0]['request'];
    $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($request->getUri()->getPath())->toBe('/internal/v1/actor-context/resolve')
        ->and($envelope['scope'])->toBe([
            'type' => 'school', 'owner' => 'school', 'id' => $this->school, 'purpose' => 'school_membership_reader.in_school',
        ])->and($envelope['payload'])->toBe([
            'actor_id' => $this->actor, 'school_id' => $this->school, 'permissions' => [], 'purpose' => 'school_membership_reader.in_school',
        ]);
});

it('keeps student and parent identity facts separate from staff positions', function (bool $student, bool $parent): void {
    $this->facts['memberships'][0] = array_replace($this->membership, [
        'student' => $student, 'parent' => $parent, 'staff' => false,
        'positions' => [], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
    ]);
    ($this->plan)($this->facts);
    $data = ($this->read)();
    expect($data->student)->toBe($student)->and($data->parent)->toBe($parent)
        ->and($data->positions)->toBe([])->and($data->homeroomClassIds)->toBe([])
        ->and($data->hasMembership())->toBeTrue();
})->with(['student' => [true, false], 'parent' => [false, true]]);

it('maps an answered empty membership to negative facts', function (): void {
    $this->facts['memberships'] = [];
    ($this->plan)($this->facts);
    $data = ($this->read)();
    expect($data->student)->toBeFalse()->and($data->parent)->toBeFalse()
        ->and($data->positions)->toBe([])->and($data->homeroomClassIds)->toBe([])
        ->and($data->hasMembership())->toBeFalse()->and($this->history)->toHaveCount(1);
});

it('reads fresh authority facts after membership withdrawal without caching', function (): void {
    ($this->plan)($this->facts);
    expect(($this->read)()->positions)->toBe(['secretary', 'teacher']);
    $this->facts['memberships'] = [];
    $this->facts['decision_version'] = 'v1:withdrawn';
    ($this->plan)($this->facts);
    expect(($this->read)()->hasMembership())->toBeFalse()->and($this->history)->toHaveCount(2);
    $first = json_decode((string) $this->history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    $second = json_decode((string) $this->history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($second['operation_id'])->not->toBe($first['operation_id']);
});

it('rejects foreign actor facts and foreign or ambiguous school memberships', function (string $kind): void {
    if ($kind === 'actor') {
        $this->facts['actor_id'] = $this->foreign;
    } elseif ($kind === 'school') {
        $this->facts['memberships'][0]['school_id'] = $this->foreign;
    } else {
        $this->facts['memberships'][] = $this->membership;
    }
    ($this->plan)($this->facts);
    expect($this->read)->toThrow(CapabilityUnavailable::class)->and($this->history)->toHaveCount(1);
})->with(['actor', 'school', 'duplicate']);

it('rejects malformed owner facts through the response contract', function (string $kind): void {
    if ($kind === 'positions') {
        $this->facts['memberships'][0]['positions'] = [123];
    } elseif ($kind === 'membership') {
        unset($this->facts['memberships']);
    } else {
        $this->facts['decision_version'] = '';
    }
    ($this->plan)($this->facts);
    expect($this->read)->toThrow(CapabilityUnavailable::class)->and($this->history)->toHaveCount(1);
})->with(['positions', 'membership', 'version']);

it('refuses a foreign school or a platform or other tenant before IO', function (string $type): void {
    $key = match ($type) {
        'platform' => TenantKey::platform(),
        'person' => new TenantKey('person', $this->actor),
        default => new TenantKey('school', $this->foreign),
    };
    expect(fn () => $this->tenant->runFor($key, fn () => $this->reader->inSchool($this->actor, $this->school)))
        ->toThrow(LogicException::class)->and($this->history)->toBe([]);
})->with(['school', 'platform', 'person']);

it('refuses a missing tenant before IO', function (): void {
    $this->tenant->clear();
    expect(fn () => $this->reader->inSchool($this->actor, $this->school))->toThrow(LogicException::class)
        ->and($this->history)->toBe([]);
});

it('refuses an invalid subject through the request contract before IO', function (): void {
    $this->actor = 'invalid-actor';
    expect($this->read)->toThrow(CapabilityUnavailable::class)->and($this->history)->toBe([]);
});

it('fails closed after a successful read when the owner refuses or times out without retrying', function (string $scenario): void {
    ($this->plan)($this->facts);
    expect(($this->read)()->hasMembership())->toBeTrue();
    $this->double->plan(['school.actor_context.resolve' => [
        'scenario' => $scenario, 'data' => ['result' => $this->facts], 'delay_ms' => 1500,
    ]]);
    try {
        ($this->read)();
        $this->fail('owner failure must not become cached membership or a negative success');
    } catch (CapabilityUnavailable $failure) {
        expect($failure->owner)->toBe('school')
            ->and($failure->reason)->toBe($scenario === 'timeout' ? 'wire:timeout:unknown'
                : ($scenario === 'reject' ? 'wire:invalid:not_applied' : 'wire:unavailable:not_applied'));
    }
    expect($this->history)->toHaveCount(2);
})->with(['reject', 'unavailable', 'timeout']);

it('fails closed when the school owner connection is lost without retrying', function (): void {
    ($this->plan)($this->facts);
    expect(($this->read)()->hasMembership())->toBeTrue();
    $this->double->stop();
    try {
        ($this->read)();
        $this->fail('owner failure must not become cached membership or a negative success');
    } catch (CapabilityUnavailable $failure) {
        // A stopped server can refuse a connection or lose the reply on an existing connection.
        expect($failure->owner)->toBe('school')
            ->and($failure->operation)->toBe('public.school.school_membership_reader.inSchool')
            ->and($failure->reason)->toBeIn(['wire:unavailable:not_applied', 'wire:timeout:unknown']);
    }
    expect($this->history)->toHaveCount(2);
});

it('binds the school port to the HTTP adapter and reads from the configured owner', function (): void {
    ($this->plan)($this->facts);
    $endpoint = $this->double->endpoint();
    putenv('PUBLIC_SCHOOL_URL='.$endpoint->baseUrl);
    putenv('PUBLIC_SCHOOL_CREDENTIAL='.substr($endpoint->authorization(), strlen('Bearer ')));
    $reader = app(SchoolMembershipReader::class);
    expect($reader)->toBeInstanceOf(HttpSchoolMembershipReader::class);
    $data = $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $reader->inSchool($this->actor, $this->school));
    expect($data->positions)->toBe(['secretary', 'teacher']);
});

it('preserves the retained activation operation id through the provider context factory', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('PUBLIC_SCHOOL_URL='.$endpoint->baseUrl);
    putenv('PUBLIC_SCHOOL_CREDENTIAL='.substr($endpoint->authorization(), strlen('Bearer ')));
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $direct = new HttpEnrollmentService(new WireClient($catalog, $endpoint), $this->tenant);
    $bound = app(EnrollmentService::class);
    $operationId = CallContext::uuid();
    $enrollmentId = CallContext::uuid();
    $result = [
        'enrollment_id' => $enrollmentId,
        'student_id' => $this->actor,
        'school_id' => $this->school,
        'education_form' => 'full_time',
        'entry_basis' => 'initial',
        'enrolled_at' => '2026-10-22',
        'class_enrollment_id' => null,
    ];
    $plan = fn (array $data) => $this->double->plan([
        'school.enrollment.activate' => ['scenario' => 'success', 'data' => ['result' => $data]],
    ]);
    $activate = fn (EnrollmentService $service) => $this->tenant->runFor(new TenantKey('school', $this->school),
        fn () => $service->activate($this->actor, $this->school, 'full_time', '2026-10-22', $this->actor, operationId: $operationId));

    $plan($result);
    expect($activate($direct)->enrollmentId)->toBe($enrollmentId);

    $plan(array_replace($result, ['enrollment_id' => CallContext::uuid()]));
    expect($bound)->toBeInstanceOf(HttpEnrollmentService::class)
        ->and($activate($bound)->enrollmentId)->toBe($enrollmentId);
});

it('fails closed at resolution when the owner endpoint is unconfigured', function (): void {
    putenv('PUBLIC_SCHOOL_URL');
    putenv('PUBLIC_SCHOOL_CREDENTIAL');
    expect(fn () => app(SchoolMembershipReader::class))->toThrow(CapabilityUnavailable::class, 'wire:unconfigured');
});
