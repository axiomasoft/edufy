<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Identity\Infrastructure\Clients\School\HttpSchoolMembershipReader;

require_once dirname(__DIR__).'/Support/IdentitySchoolCoreTransport.php';

uses(ServiceTestCase::class, IdentitySchoolCoreTransport::class);

beforeEach(function (): void {
    $this->startSchoolCoreTransport();
});

afterEach(function (): void {
    $this->double->stop();
});

it('maps current actor memberships to the selector with exact platform scope and purpose', function (string $scope): void {
    $tenant = app(TenantContext::class);
    $key = $scope === 'school' ? new TenantKey('school', IDENTITY_CORE_OTHER) : TenantKey::platform();
    $tenant->runFor($key, function () use ($tenant, $key): void {
        expect($this->reader->schoolIds(IDENTITY_CORE_ACTOR))->toBe([IDENTITY_CORE_SCHOOL])
            ->and($tenant->key())->toBe($key);
    });
    expect($this->history)->toHaveCount(1);
    $request = $this->history[0]['request'];
    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($request->getUri()->getPath())->toBe('/internal/v1/actor-context/resolve')
        ->and($body['scope'])->toBe(['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'actor_context.resolve'])
        ->and($body['payload'])->toBe([
            'actor_id' => IDENTITY_CORE_ACTOR, 'school_id' => null, 'permissions' => [], 'purpose' => 'school_membership_reader.school_ids',
        ]);
})->with(['platform', 'school']);

it('maps student parent and staff identity facts to available schools', function (string $kind): void {
    $facts = identityCoreFacts();
    $entry = &$facts['memberships'][0];
    $entry['student'] = $kind === 'student';
    $entry['parent'] = $kind === 'parent';
    $entry['staff'] = $kind === 'staff';
    $entry['staff_verified'] = $kind === 'staff';
    $entry['positions'] = $kind === 'staff' ? ['teacher'] : [];
    $entry['homeroom_class_ids'] = $kind === 'staff' ? [IDENTITY_CORE_OTHER] : [];
    $entry['teaching_class_ids'] = $kind === 'staff' ? [IDENTITY_CORE_OTHER] : [];
    $second = $entry;
    $second['school_id'] = IDENTITY_CORE_OTHER;
    $facts['memberships'][] = $second;
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    expect($this->reader->schoolIds(IDENTITY_CORE_ACTOR))->toBe([IDENTITY_CORE_SCHOOL, IDENTITY_CORE_OTHER]);
})->with(['student', 'parent', 'staff']);

it('rechecks membership and preserves an answered empty selector', function (): void {
    expect($this->reader->schoolIds(IDENTITY_CORE_ACTOR))->toBe([IDENTITY_CORE_SCHOOL]);
    $facts = identityCoreFacts();
    $facts['memberships'] = [];
    $facts['decision_version'] = 'v1:removed';
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    expect($this->reader->schoolIds(IDENTITY_CORE_ACTOR))->toBe([])->and($this->history)->toHaveCount(2);
});

it('fails closed on malformed or mismatched actor facts', function (string $invalid): void {
    $facts = identityCoreFacts();
    switch ($invalid) {
        case 'foreign actor':
            $facts['actor_id'] = IDENTITY_CORE_OTHER;
            break;
        case 'duplicate school':
            $facts['memberships'][] = $facts['memberships'][0];
            break;
        case 'invalid school':
            $facts['memberships'][0]['school_id'] = 'not-a-uuid';
            break;
        case 'invalid position':
            $facts['memberships'][0]['positions'] = [123];
            break;
        case 'missing version':
            unset($facts['decision_version']);
            break;
        case 'empty version':
            $facts['decision_version'] = '';
            break;
        case 'unsolicited role':
            $facts['roles'] = [['permission' => 'app.school.read', 'role' => 'director']];
            break;
        case 'staff contradiction':
            $facts['memberships'][0]['positions'] = ['director'];
            break;
        case 'verification contradiction':
            $facts['memberships'][0]['staff_verified'] = true;
            break;
        case 'no membership':
            $facts['memberships'][0]['student'] = false;
            break;
    }
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    expect(fn () => $this->reader->schoolIds(IDENTITY_CORE_ACTOR))->toThrow(CapabilityUnavailable::class)
        ->and($this->history)->toHaveCount(1);
})->with(['foreign actor', 'duplicate school', 'invalid school', 'invalid position', 'missing version', 'empty version',
    'unsolicited role', 'staff contradiction', 'verification contradiction', 'no membership']);

it('does not turn a rejected unavailable or lost read into absence or reuse a previous answer', function (string $scenario): void {
    expect($this->reader->schoolIds(IDENTITY_CORE_ACTOR))->toBe([IDENTITY_CORE_SCHOOL]);
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => $scenario, 'delay_ms' => 900]]);
    try {
        $this->reader->schoolIds(IDENTITY_CORE_ACTOR);
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $error) {
        expect($error->owner)->toBe('school')->and($error->operation)->toBe('identity.school_memberships');
    }
    expect($this->history)->toHaveCount(2);
})->with(['reject', 'unavailable', 'timeout']);

it('rejects an invalid actor before HTTP and names unconfigured transport', function (): void {
    expect(fn () => $this->reader->schoolIds('invalid'))->toThrow(CapabilityUnavailable::class)
        ->and($this->history)->toBe([])
        ->and(fn () => (new HttpSchoolMembershipReader(null))->schoolIds(IDENTITY_CORE_ACTOR))->toThrow(CapabilityUnavailable::class);
});
