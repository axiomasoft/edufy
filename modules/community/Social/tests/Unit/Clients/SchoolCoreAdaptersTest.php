<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Social\Infrastructure\Clients\School\HttpSchoolAudience;
use Social\Infrastructure\Clients\School\HttpSchoolMembershipReader;

const SOCIAL_CORE_SCHOOL = '01920000-0000-7000-8000-0000000006a1';
const SOCIAL_CORE_ACTOR = '01920000-0000-7000-8000-0000000006b1';
const SOCIAL_CORE_CLASS = '01920000-0000-7000-8000-0000000006c1';
const SOCIAL_CORE_FOREIGN = '01920000-0000-7000-8000-0000000006d1';

function socialCoreActorFacts(array $changes = []): array
{
    return array_replace_recursive([
        'actor_id' => SOCIAL_CORE_ACTOR,
        'memberships' => [[
            'school_id' => SOCIAL_CORE_SCHOOL, 'student' => true, 'parent' => true, 'staff' => true, 'staff_verified' => true,
            'positions' => ['director'], 'homeroom_class_ids' => [SOCIAL_CORE_CLASS], 'teaching_class_ids' => [SOCIAL_CORE_CLASS],
        ]],
        'roles' => [], 'decision_version' => 'v1:one',
    ], $changes);
}

beforeEach(function (): void {
    for ($dir = __DIR__; ! is_dir($dir.'/contracts/_shared'); $dir = dirname($dir)) {
        if ($dir === dirname($dir)) {
            throw new RuntimeException('contracts not found');
        }
    }
    $this->requests = [];
    $this->school = SOCIAL_CORE_SCHOOL;
    $this->answer = socialCoreActorFacts();
    $this->failure = null;
    $handler = function (RequestInterface $request): Response {
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->requests[] = ['path' => $request->getUri()->getPath(), ...$body];
        if ($this->failure === 'connect') {
            throw new ConnectException('owner unavailable', $request);
        }
        if ($this->failure === 'unavailable') {
            return new Response(503, [], json_encode([
                'operation_id' => $body['operation_id'], 'correlation_id' => $body['correlation_id'], 'code' => 'unavailable', 'outcome' => 'not_applied',
                'retryable' => true, 'details' => [],
            ], JSON_THROW_ON_ERROR));
        }

        return new Response(200, [], json_encode([
            'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $this->answer],
        ], JSON_THROW_ON_ERROR));
    };
    $client = new WireClient(new ContractCatalog($dir.'/contracts'),
        new OwnerEndpoint('community', 'school', 'http://school.invalid', str_repeat('s', 32), testing: true),
        http: new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, 10, $handler)))]));
    $this->context = function (string $purpose, ?string $schoolId): CallContext {
        $schoolId ??= $this->school;

        return new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose,
        ]);
    };
    $this->memberships = new HttpSchoolMembershipReader($client, $this->context);
    $this->audience = new HttpSchoolAudience($client, $this->context);
});

it('maps membership from fresh actor context without an Identity relay or cache', function (): void {
    $facts = $this->memberships->inSchool(SOCIAL_CORE_ACTOR, SOCIAL_CORE_SCHOOL);
    expect($facts->student)->toBeTrue()->and($facts->parent)->toBeTrue()
        ->and($facts->positions)->toBe(['director'])->and($facts->homeroomClassIds)->toBe([SOCIAL_CORE_CLASS]);
    $this->answer = ['actor_id' => SOCIAL_CORE_ACTOR, 'memberships' => [], 'roles' => [], 'decision_version' => 'v1:two'];
    expect($this->memberships->inSchool(SOCIAL_CORE_ACTOR, SOCIAL_CORE_SCHOOL)->hasMembership())->toBeFalse()
        ->and($this->requests)->toHaveCount(2);
    foreach ($this->requests as $request) {
        expect($request['path'])->toBe('/internal/v1/actor-context/resolve')
            ->and($request['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => SOCIAL_CORE_SCHOOL, 'purpose' => 'school_membership_reader.in_school'])
            ->and($request['payload'])->toBe(['actor_id' => SOCIAL_CORE_ACTOR, 'school_id' => SOCIAL_CORE_SCHOOL, 'permissions' => [], 'purpose' => 'school_membership_reader.in_school']);
    }
});

it('refuses foreign actor or school facts', function (string $foreign): void {
    $this->answer = $foreign === 'actor' ? socialCoreActorFacts(['actor_id' => SOCIAL_CORE_FOREIGN])
        : socialCoreActorFacts(['memberships' => [['school_id' => SOCIAL_CORE_FOREIGN]]]);
    expect(fn () => $this->memberships->inSchool(SOCIAL_CORE_ACTOR, SOCIAL_CORE_SCHOOL))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toHaveCount(1);
})->with(['actor', 'school']);

it('asks each audience selector with its exact school and historical choice', function (string $method, array $args, array $payload): void {
    $this->answer = ['actor_ids' => [SOCIAL_CORE_ACTOR], 'complete' => true];
    expect($this->audience->{$method}(...$args))->toBe([SOCIAL_CORE_ACTOR])->and($this->requests)->toHaveCount(1);
    $request = $this->requests[0];
    $purpose = 'school_audience.'.strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $method));
    expect($request['path'])->toBe('/internal/v1/audience/resolve')
        ->and($request['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => SOCIAL_CORE_SCHOOL, 'purpose' => $purpose])
        ->and($request['payload'])->toBe(['school_id' => SOCIAL_CORE_SCHOOL, ...$payload]);
})->with([
    'historical students' => ['classStudentIds', [SOCIAL_CORE_CLASS, true], ['selector' => 'class_students', 'class_id' => SOCIAL_CORE_CLASS, 'include_historical' => true]],
    'current students' => ['classStudentIds', [SOCIAL_CORE_CLASS, false], ['selector' => 'class_students', 'class_id' => SOCIAL_CORE_CLASS, 'include_historical' => false]],
    'teachers' => ['classTeacherUserIds', [SOCIAL_CORE_CLASS], ['selector' => 'class_teachers', 'class_id' => SOCIAL_CORE_CLASS]],
    'school students' => ['schoolStudentIds', [SOCIAL_CORE_SCHOOL], ['selector' => 'school_students']],
    'school staff' => ['schoolStaffUserIds', [SOCIAL_CORE_SCHOOL], ['selector' => 'school_staff']],
]);

it('maps the current school enrollment without adding a date filter', function (): void {
    $this->answer = ['students' => [['student_id' => SOCIAL_CORE_ACTOR, 'enrolled' => false, 'class_ids' => []]]];
    expect($this->audience->isStudentEnrolled(SOCIAL_CORE_ACTOR, SOCIAL_CORE_SCHOOL))->toBeFalse()
        ->and($this->requests)->toHaveCount(1)
        ->and($this->requests[0]['path'])->toBe('/internal/v1/enrollment/verify')
        ->and($this->requests[0]['payload'])->toBe(['school_id' => SOCIAL_CORE_SCHOOL, 'student_ids' => [SOCIAL_CORE_ACTOR]]);
});

it('refuses an omitted enrollment fact instead of inventing a negative answer', function (): void {
    $this->answer = ['students' => []];
    expect(fn () => $this->audience->isStudentEnrolled(SOCIAL_CORE_ACTOR, SOCIAL_CORE_SCHOOL))->toThrow(CapabilityUnavailable::class);
});

it('fails closed after a successful read when the school owner becomes unavailable', function (string $failure): void {
    expect($this->memberships->inSchool(SOCIAL_CORE_ACTOR, SOCIAL_CORE_SCHOOL)->hasMembership())->toBeTrue();
    $this->failure = $failure;
    expect(fn () => $this->memberships->inSchool(SOCIAL_CORE_ACTOR, SOCIAL_CORE_SCHOOL))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toHaveCount(2);
})->with(['connect', 'unavailable']);

it('refuses class-only reads without an authoritative school context before IO', function (): void {
    $this->school = null;
    expect(fn () => $this->audience->classStudentIds(SOCIAL_CORE_CLASS, false))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toBe([]);
});

it('asks class structure once in the current school tenant for archival facts', function (): void {
    $this->answer = ['school' => null, 'classes' => [[
        'id' => SOCIAL_CORE_CLASS, 'school_id' => SOCIAL_CORE_SCHOOL, 'academic_year_id' => SOCIAL_CORE_CLASS,
        'grade' => 8, 'is_active' => false, 'year_is_current' => false,
    ]], 'academic_year' => null, 'max_active_grade' => null];
    expect($this->audience->classArchiveFacts(SOCIAL_CORE_CLASS))->toBe([
        'school_id' => SOCIAL_CORE_SCHOOL, 'class_id' => SOCIAL_CORE_CLASS, 'year_is_current' => false,
    ])->and($this->requests)->toHaveCount(1)
        ->and($this->requests[0]['path'])->toBe('/internal/v1/structure/read')
        ->and($this->requests[0]['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => SOCIAL_CORE_SCHOOL, 'purpose' => 'school_audience.class_archive_facts'])
        ->and($this->requests[0]['payload'])->toBe(['school_id' => SOCIAL_CORE_SCHOOL, 'class_ids' => [SOCIAL_CORE_CLASS], 'include' => ['classes']]);
});

it('refuses foreign class structure facts', function (string $kind): void {
    $this->answer = ['school' => null, 'classes' => [[
        'id' => $kind === 'id' ? SOCIAL_CORE_FOREIGN : SOCIAL_CORE_CLASS,
        'school_id' => $kind === 'school' ? SOCIAL_CORE_FOREIGN : SOCIAL_CORE_SCHOOL,
        'academic_year_id' => SOCIAL_CORE_CLASS, 'grade' => 8, 'is_active' => true, 'year_is_current' => true,
    ]], 'academic_year' => null, 'max_active_grade' => null];
    expect(fn () => $this->audience->classArchiveFacts(SOCIAL_CORE_CLASS))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toHaveCount(1);
})->with(['id', 'school']);
