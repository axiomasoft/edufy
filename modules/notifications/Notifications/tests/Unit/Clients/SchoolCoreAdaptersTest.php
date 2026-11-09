<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Notifications\Infrastructure\Clients\School\HttpClubVettingAudienceReader;
use Notifications\Infrastructure\Clients\School\HttpCrisisStakeholderReader;
use Notifications\Infrastructure\Clients\School\HttpManualCrisisStaffAudience;
use Notifications\Infrastructure\Clients\School\HttpSchoolMembershipReader;

/** Actual adapters and WireClient against the School contract double; component evidence only. */
const NOTIFICATIONS_CORE_SCHOOL = '01920000-0000-7000-8000-0000000007a1';
const NOTIFICATIONS_CORE_ACTOR = '01920000-0000-7000-8000-0000000007b1';
const NOTIFICATIONS_CORE_OTHER = '01920000-0000-7000-8000-0000000007c1';

function notificationsCoreActorFacts(): array
{
    return [
        'actor_id' => NOTIFICATIONS_CORE_ACTOR,
        'memberships' => [[
            'school_id' => NOTIFICATIONS_CORE_SCHOOL, 'student' => false, 'parent' => true,
            'staff' => false, 'staff_verified' => false, 'positions' => [], 'homeroom_class_ids' => [], 'teaching_class_ids' => [],
        ]],
        'roles' => [], 'decision_version' => 'v1:first',
    ];
}

function notificationsCoreRead(string $port): array
{
    return match ($port) {
        'membership' => test()->memberships->schoolIds(NOTIFICATIONS_CORE_ACTOR),
        'crisis' => test()->tenant->runFor(new TenantKey('school', NOTIFICATIONS_CORE_SCHOOL),
            fn () => test()->crisis->recipientUserIds(NOTIFICATIONS_CORE_ACTOR, ['parent', 'homeroom'])),
        'admins' => test()->tenant->runFor(new TenantKey('school', NOTIFICATIONS_CORE_SCHOOL),
            fn () => test()->admins->currentAdminIds(NOTIFICATIONS_CORE_SCHOOL)),
        'club' => test()->tenant->runFor(new TenantKey('school', NOTIFICATIONS_CORE_SCHOOL),
            fn () => test()->clubVetting->recipientIds(NOTIFICATIONS_CORE_ACTOR, 'submitted')),
    };
}

beforeEach(function (): void {
    for ($dir = __DIR__; ! is_dir($dir.'/contracts/_shared'); $dir = dirname($dir)) {
        if ($dir === dirname($dir)) {
            throw new RuntimeException('contracts not found');
        }
    }
    $catalog = new ContractCatalog($dir.'/contracts');
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'notifications',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/notifications-core-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->history = [];
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($this->history));
    $client = new WireClient($catalog, $this->double->endpoint(), ['connect' => 0.1, 'default' => 0.3], new Client(['handler' => $stack]));
    $this->tenant = new TenantContextResolver;
    $this->memberships = new HttpSchoolMembershipReader($client);
    $this->crisis = new HttpCrisisStakeholderReader($client, $this->tenant);
    $this->admins = new HttpManualCrisisStaffAudience($client, $this->tenant);
    $this->clubVetting = new HttpClubVettingAudienceReader($client, $this->tenant);
    $this->double->plan([
        'school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => notificationsCoreActorFacts()]],
        'school.audience.resolve' => ['scenario' => 'success', 'data' => ['result' => ['actor_ids' => [NOTIFICATIONS_CORE_OTHER], 'complete' => true]]],
    ]);
});

afterEach(function (): void {
    $this->double->stop();
});

it('lists the requested actor schools in explicit platform scope without choosing a delivery tenant or caching', function (): void {
    expect($this->tenant->runFor(new TenantKey('school', NOTIFICATIONS_CORE_OTHER),
        fn () => $this->memberships->schoolIds(NOTIFICATIONS_CORE_ACTOR)))->toBe([NOTIFICATIONS_CORE_SCHOOL]);
    $facts = notificationsCoreActorFacts();
    $facts['memberships'] = [];
    $facts['decision_version'] = 'v1:next';
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    expect($this->memberships->schoolIds(NOTIFICATIONS_CORE_ACTOR))->toBe([])->and($this->history)->toHaveCount(2);
    foreach ($this->history as $exchange) {
        $request = $exchange['request'];
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        expect($request->getUri()->getPath())->toBe('/internal/v1/actor-context/resolve')
            ->and($body['scope'])->toBe(['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'actor_context.resolve'])
            ->and($body['payload'])->toBe(['actor_id' => NOTIFICATIONS_CORE_ACTOR, 'school_id' => null, 'permissions' => [], 'purpose' => 'school_membership_reader.school_ids']);
    }
});

it('refuses foreign actor facts and duplicate school facts', function (string $invalid): void {
    $facts = notificationsCoreActorFacts();
    if ($invalid === 'actor') {
        $facts['actor_id'] = NOTIFICATIONS_CORE_OTHER;
    } else {
        $facts['memberships'][] = $facts['memberships'][0];
    }
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    expect(fn () => notificationsCoreRead('membership'))->toThrow(CapabilityUnavailable::class)
        ->and($this->history)->toHaveCount(1);
})->with(['actor', 'duplicate school']);

it('resolves only the current school audience and sends the exact selector and subject roles', function (string $port): void {
    expect(notificationsCoreRead($port))->toBe([NOTIFICATIONS_CORE_OTHER]);
    $request = $this->history[0]['request'];
    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($request->getUri()->getPath())->toBe('/internal/v1/audience/resolve')
        ->and($body['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => NOTIFICATIONS_CORE_SCHOOL, 'purpose' => 'audience.resolve'])
        ->and($body['payload'])->toBe(match ($port) {
            'crisis' => ['school_id' => NOTIFICATIONS_CORE_SCHOOL, 'selector' => 'crisis_stakeholders', 'student_id' => NOTIFICATIONS_CORE_ACTOR, 'roles' => ['parent', 'homeroom']],
            'club' => ['school_id' => NOTIFICATIONS_CORE_SCHOOL, 'selector' => 'club_vetting_recipients',
                'club_vetting' => ['verification_id' => NOTIFICATIONS_CORE_ACTOR, 'status' => 'submitted', 'resolution_kind' => null]],
            default => ['school_id' => NOTIFICATIONS_CORE_SCHOOL, 'selector' => 'school_admins'],
        });
    $this->double->plan(['school.audience.resolve' => ['scenario' => 'success', 'data' => ['result' => ['actor_ids' => [], 'complete' => true]]]]);
    expect(notificationsCoreRead($port))->toBe([])->and($this->history)->toHaveCount(2);
})->with(['crisis', 'admins', 'club']);

it('requires a complete correctly shaped audience even when some recipients are present', function (string $port, string $invalid): void {
    $answer = match ($invalid) {
        'incomplete' => ['actor_ids' => [NOTIFICATIONS_CORE_OTHER], 'complete' => false],
        'missing completeness' => ['actor_ids' => [NOTIFICATIONS_CORE_OTHER]],
        'invalid identity' => ['actor_ids' => ['not-a-uuid'], 'complete' => true],
    };
    $this->double->plan(['school.audience.resolve' => ['scenario' => 'success', 'data' => ['result' => $answer]]]);
    expect(fn () => notificationsCoreRead($port))->toThrow(CapabilityUnavailable::class)
        ->and($this->history)->toHaveCount(1);
})->with(['crisis', 'admins', 'club'])->with(['incomplete', 'missing completeness', 'invalid identity']);

it('keeps manual admin normalization and deduplication', function (): void {
    $this->double->plan(['school.audience.resolve' => ['scenario' => 'success', 'data' => ['result' => [
        'actor_ids' => [strtoupper(NOTIFICATIONS_CORE_OTHER), NOTIFICATIONS_CORE_OTHER], 'complete' => true,
    ]]]]);
    expect(notificationsCoreRead('admins'))->toBe([NOTIFICATIONS_CORE_OTHER]);
});

it('fails closed after a successful read without stale reuse or automatic retries', function (string $port, string $scenario): void {
    notificationsCoreRead($port);
    $operation = $port === 'membership' ? 'school.actor_context.resolve' : 'school.audience.resolve';
    $this->double->plan([$operation => ['scenario' => $scenario, 'delay_ms' => 900]]);
    try {
        notificationsCoreRead($port);
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $error) {
        expect($error->owner)->toBe('school')->and($this->history)->toHaveCount(2);
    }
})->with(['membership', 'crisis', 'admins', 'club'])->with(['unavailable', 'reject', 'timeout']);

it('resolves a platform club verification only in the explicit platform contour', function (): void {
    expect($this->tenant->runFor(TenantKey::platform(),
        fn () => $this->clubVetting->recipientIds(NOTIFICATIONS_CORE_ACTOR, 'rejected', 'revoked')))->toBe([NOTIFICATIONS_CORE_OTHER]);
    $body = json_decode((string) $this->history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($body['scope'])->toBe(['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'audience.resolve'])
        ->and($body['payload'])->toBe(['school_id' => null, 'selector' => 'club_vetting_recipients',
            'club_vetting' => ['verification_id' => NOTIFICATIONS_CORE_ACTOR, 'status' => 'rejected', 'resolution_kind' => 'revoked']]);
});

it('rejects platform or mismatched school audience context before HTTP', function (string $port): void {
    expect(fn () => $this->tenant->runFor(TenantKey::platform(), fn () => $port === 'crisis'
        ? $this->crisis->recipientUserIds(NOTIFICATIONS_CORE_ACTOR, ['parent'])
        : $this->admins->currentAdminIds(NOTIFICATIONS_CORE_SCHOOL)))
        ->toThrow($port === 'crisis' ? CapabilityUnavailable::class : LogicException::class);
    if ($port === 'admins') {
        expect(fn () => $this->tenant->runFor(new TenantKey('school', NOTIFICATIONS_CORE_OTHER),
            fn () => $this->admins->currentAdminIds(NOTIFICATIONS_CORE_SCHOOL)))->toThrow(LogicException::class);
    }
    expect($this->history)->toBe([]);
})->with(['crisis', 'admins']);

it('rejects an invalid crisis subject before HTTP', function (): void {
    expect(fn () => $this->tenant->runFor(new TenantKey('school', NOTIFICATIONS_CORE_SCHOOL),
        fn () => $this->crisis->recipientUserIds('invalid', ['parent'])))->toThrow(CapabilityUnavailable::class)
        ->and($this->history)->toBe([]);
});
