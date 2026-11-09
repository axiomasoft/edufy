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
use Messenger\Infrastructure\Clients\School\HttpSchoolCoreReaders;
use Psr\Http\Message\RequestInterface;

const MESSENGER_CORE_SCHOOL = '01920000-0000-7000-8000-0000000006a1';
const MESSENGER_CORE_ACTOR = '01920000-0000-7000-8000-0000000006b1';
const MESSENGER_CORE_CLASS = '01920000-0000-7000-8000-0000000006c1';
const MESSENGER_CORE_FOREIGN = '01920000-0000-7000-8000-0000000006d1';

function messengerCoreActorFacts(array $changes = []): array
{
    return array_replace_recursive([
        'actor_id' => MESSENGER_CORE_ACTOR,
        'memberships' => [[
            'school_id' => MESSENGER_CORE_SCHOOL, 'student' => true, 'parent' => true, 'staff' => true, 'staff_verified' => true,
            'positions' => ['director'], 'homeroom_class_ids' => [MESSENGER_CORE_CLASS], 'teaching_class_ids' => [MESSENGER_CORE_CLASS],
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
    $this->school = MESSENGER_CORE_SCHOOL;
    $this->answer = messengerCoreActorFacts();
    $this->failure = null;
    $this->responseStatus = 'done';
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
            'operation_id' => $body['operation_id'], 'status' => $this->responseStatus, 'revision' => null, 'data' => ['result' => $this->answer],
        ], JSON_THROW_ON_ERROR));
    };
    $this->client = new WireClient(new ContractCatalog($dir.'/contracts'),
        new OwnerEndpoint('community', 'school', 'http://school.invalid', str_repeat('s', 32), testing: true),
        http: new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, 10, $handler)))]));
    $this->context = function (string $purpose, ?string $schoolId): CallContext {
        $schoolId ??= $this->school;

        return new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose,
        ]);
    };
    $this->readers = new HttpSchoolCoreReaders($this->client, $this->context);
});

it('maps membership and teaching from separate fresh school actor context reads', function (): void {
    $facts = $this->readers->inSchool(MESSENGER_CORE_ACTOR, MESSENGER_CORE_SCHOOL);
    expect($facts->student)->toBeTrue()->and($facts->parent)->toBeTrue()
        ->and($facts->positions)->toBe(['director'])->and($facts->homeroomClassIds)->toBe([MESSENGER_CORE_CLASS])
        ->and($this->readers->teaches(MESSENGER_CORE_ACTOR, MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toBeTrue();
    $this->answer = ['actor_id' => MESSENGER_CORE_ACTOR, 'memberships' => [], 'roles' => [], 'decision_version' => 'v1:two'];
    expect($this->readers->inSchool(MESSENGER_CORE_ACTOR, MESSENGER_CORE_SCHOOL)->hasMembership())->toBeFalse()
        ->and($this->readers->teaches(MESSENGER_CORE_ACTOR, MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toBeFalse()
        ->and($this->requests)->toHaveCount(4);
    foreach ($this->requests as $i => $request) {
        $purpose = $i % 2 === 0 ? 'school_membership_reader.in_school' : 'class_teaching_reader.teaches';
        expect($request['path'])->toBe('/internal/v1/actor-context/resolve')
            ->and($request['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => MESSENGER_CORE_SCHOOL, 'purpose' => $purpose])
            ->and($request['payload'])->toBe(['actor_id' => MESSENGER_CORE_ACTOR, 'school_id' => MESSENGER_CORE_SCHOOL, 'permissions' => [], 'purpose' => $purpose]);
    }
});

it('reads a complete current class roster without retaining a previous audience', function (): void {
    $this->answer = ['actor_ids' => [MESSENGER_CORE_ACTOR], 'complete' => true];
    expect($this->readers->studentIds(MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toBe([MESSENGER_CORE_ACTOR]);
    $this->answer = ['actor_ids' => [], 'complete' => true];
    expect($this->readers->studentIds(MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toBe([])
        ->and($this->requests)->toHaveCount(2);
    foreach ($this->requests as $request) {
        expect($request['path'])->toBe('/internal/v1/audience/resolve')
            ->and($request['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => MESSENGER_CORE_SCHOOL, 'purpose' => 'class_student_reader.student_ids'])
            ->and($request['payload'])->toBe(['school_id' => MESSENGER_CORE_SCHOOL, 'selector' => 'class_students',
                'class_id' => MESSENGER_CORE_CLASS, 'include_historical' => false]);
    }
});

it('refuses incomplete or oversized class audiences instead of using partial parent proof', function (bool $oversized): void {
    $this->answer = ['actor_ids' => $oversized ? array_map(static fn (): string => CallContext::uuid(), range(1, 201)) : [MESSENGER_CORE_ACTOR],
        'complete' => $oversized];
    expect(fn () => $this->readers->studentIds(MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toHaveCount(1);
})->with([false, true]);

it('refuses pending school facts before treating them as current authority', function (string $method, array $args, ?array $answer): void {
    $this->responseStatus = 'pending';
    $this->answer = $answer ?? messengerCoreActorFacts();
    expect(fn () => $this->readers->{$method}(...$args))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toHaveCount(1);
})->with([
    'membership' => ['inSchool', [MESSENGER_CORE_ACTOR, MESSENGER_CORE_SCHOOL], null],
    'teaching' => ['teaches', [MESSENGER_CORE_ACTOR, MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL], null],
    'enrollment' => ['enrolled', [MESSENGER_CORE_ACTOR, '2026-10-21', MESSENGER_CORE_SCHOOL, MESSENGER_CORE_CLASS],
        ['students' => [['student_id' => MESSENGER_CORE_ACTOR, 'enrolled' => true, 'class_ids' => [MESSENGER_CORE_CLASS]]]]],
    'structure' => ['get', [MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL],
        ['school' => null, 'classes' => [], 'academic_year' => null, 'max_active_grade' => null]],
    'roster' => ['studentIds', [MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL], ['actor_ids' => [MESSENGER_CORE_ACTOR], 'complete' => true]],
]);

it('refuses foreign actor or school facts for membership and teaching', function (string $foreign): void {
    $this->answer = $foreign === 'actor' ? messengerCoreActorFacts(['actor_id' => MESSENGER_CORE_FOREIGN])
        : messengerCoreActorFacts(['memberships' => [['school_id' => MESSENGER_CORE_FOREIGN]]]);
    expect(fn () => $this->readers->inSchool(MESSENGER_CORE_ACTOR, MESSENGER_CORE_SCHOOL))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => $this->readers->teaches(MESSENGER_CORE_ACTOR, MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toHaveCount(2);
})->with(['actor', 'school']);

it('maps a dated class enrollment in the school supplied by the gate', function (bool $enrolled): void {
    $this->school = MESSENGER_CORE_FOREIGN;
    $this->answer = ['students' => [['student_id' => MESSENGER_CORE_ACTOR, 'enrolled' => $enrolled, 'class_ids' => $enrolled ? [MESSENGER_CORE_CLASS] : []]]];
    expect($this->readers->enrolled(MESSENGER_CORE_ACTOR, '2026-10-21', MESSENGER_CORE_SCHOOL, MESSENGER_CORE_CLASS))->toBe($enrolled)
        ->and($this->requests)->toHaveCount(1)
        ->and($this->requests[0]['path'])->toBe('/internal/v1/enrollment/verify')
        ->and($this->requests[0]['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => MESSENGER_CORE_SCHOOL, 'purpose' => 'journal_student_reader.enrolled'])
        ->and($this->requests[0]['payload'])->toBe(['school_id' => MESSENGER_CORE_SCHOOL, 'student_ids' => [MESSENGER_CORE_ACTOR], 'on_date' => '2026-10-21', 'class_id' => MESSENGER_CORE_CLASS]);
})->with([true, false]);

it('refuses missing or foreign enrollment facts', function (string $kind): void {
    $this->answer = ['students' => match ($kind) {
        'missing' => [],
        'foreign student' => [['student_id' => MESSENGER_CORE_FOREIGN, 'enrolled' => true, 'class_ids' => [MESSENGER_CORE_CLASS]]],
        'foreign class' => [['student_id' => MESSENGER_CORE_ACTOR, 'enrolled' => true, 'class_ids' => [MESSENGER_CORE_FOREIGN]]],
    }];
    expect(fn () => $this->readers->enrolled(MESSENGER_CORE_ACTOR, '2026-10-21', MESSENGER_CORE_SCHOOL, MESSENGER_CORE_CLASS))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toHaveCount(1);
})->with(['missing', 'foreign student', 'foreign class']);

it('maps class structure with the authoritative gate school and returns null for an omitted class', function (): void {
    $this->answer = ['school' => null, 'classes' => [[
        'id' => MESSENGER_CORE_CLASS, 'school_id' => MESSENGER_CORE_SCHOOL, 'academic_year_id' => MESSENGER_CORE_CLASS,
        'grade' => 8, 'is_active' => false, 'year_is_current' => false,
    ]], 'academic_year' => null, 'max_active_grade' => null];
    $class = $this->readers->get(MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL);
    expect($class->id)->toBe(MESSENGER_CORE_CLASS)->and($class->schoolId)->toBe(MESSENGER_CORE_SCHOOL)
        ->and($class->academicYearId)->toBe(MESSENGER_CORE_CLASS)->and($class->grade)->toBe(8)->and($class->isActive)->toBeFalse()
        ->and($this->requests[0]['path'])->toBe('/internal/v1/structure/read')
        ->and($this->requests[0]['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => MESSENGER_CORE_SCHOOL, 'purpose' => 'school_class_reader.get'])
        ->and($this->requests[0]['payload'])->toBe(['school_id' => MESSENGER_CORE_SCHOOL, 'class_ids' => [MESSENGER_CORE_CLASS], 'include' => ['classes']]);
    $this->answer['classes'] = [];
    expect($this->readers->get(MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toBeNull()->and($this->requests)->toHaveCount(2);
});

it('refuses a class from another school or with another id', function (string $kind): void {
    $this->answer = ['school' => null, 'classes' => [[
        'id' => $kind === 'id' ? MESSENGER_CORE_FOREIGN : MESSENGER_CORE_CLASS,
        'school_id' => $kind === 'school' ? MESSENGER_CORE_FOREIGN : MESSENGER_CORE_SCHOOL,
        'academic_year_id' => MESSENGER_CORE_CLASS, 'grade' => 8, 'is_active' => true, 'year_is_current' => true,
    ]], 'academic_year' => null, 'max_active_grade' => null];
    expect(fn () => $this->readers->get(MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toHaveCount(1);
})->with(['id', 'school']);

it('fails closed on every school core port without retry or cached facts', function (string $method, array $args, string $failure): void {
    $this->answer = match ($method) {
        'inSchool', 'teaches' => messengerCoreActorFacts(),
        'enrolled' => ['students' => [['student_id' => MESSENGER_CORE_ACTOR, 'enrolled' => true, 'class_ids' => [MESSENGER_CORE_CLASS]]]],
        'get' => ['school' => null, 'classes' => [], 'academic_year' => null, 'max_active_grade' => null],
    };
    $this->readers->{$method}(...$args);
    $this->failure = $failure;
    try {
        $this->readers->{$method}(...$args);
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $e) {
        expect($e->owner)->toBe('school')->and($this->requests)->toHaveCount(2);
    }
})->with([
    'membership' => ['inSchool', [MESSENGER_CORE_ACTOR, MESSENGER_CORE_SCHOOL]],
    'teaching' => ['teaches', [MESSENGER_CORE_ACTOR, MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL]],
    'enrollment' => ['enrolled', [MESSENGER_CORE_ACTOR, '2026-10-21', MESSENGER_CORE_SCHOOL, MESSENGER_CORE_CLASS]],
    'structure' => ['get', [MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL]],
])->with(['connect', 'unavailable']);

it('refuses a mismatched school context before IO', function (): void {
    $this->readers = new HttpSchoolCoreReaders($this->client,
        static fn (string $purpose, ?string $school): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'school', 'id' => MESSENGER_CORE_FOREIGN, 'purpose' => $purpose,
        ]));
    expect(fn () => $this->readers->get(MESSENGER_CORE_CLASS, MESSENGER_CORE_SCHOOL))->toThrow(CapabilityUnavailable::class)
        ->and($this->requests)->toBe([]);
});
