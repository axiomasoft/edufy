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
use Messenger\Infrastructure\Clients\School\HttpClubReaders;

/** School club-reader consumer adapter against the school contract double: school scope always, any failure is CapabilityUnavailable. */
function messengerSchoolContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/school')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

function messengerSchoolTenant(?string $school, string $type = 'school'): TenantContext
{
    return new class($school, $type) implements TenantContext
    {
        public function __construct(private readonly ?string $school, private readonly string $type) {}

        public function key(): TenantKey
        {
            return $this->school === null ? TenantKey::platform() : new TenantKey($this->type, $this->school);
        }

        public function isPlatform(): bool
        {
            return $this->school === null;
        }

        public function assertKey(TenantKey $key): void {}

        public function runFor(TenantKey $key, callable $operation): mixed
        {
            return $operation();
        }

        public function clear(): void {}
    };
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog(messengerSchoolContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'community',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/msg-school-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->history = [];
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($this->history));
    $this->client = new WireClient($catalog, $this->double->endpoint(), http: new Client(['handler' => $stack]));
    $this->scopes = [];
    $this->context = function (string $purpose, ?string $schoolId): CallContext {
        $this->scopes[] = $schoolId;

        return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose]);
    };
});

afterEach(function (): void {
    $this->double->stop();
});

it('reads each fact from the consolidated result with the exact payload and school scope', function (): void {
    $school = '01920000-0000-7000-8000-0000000000a1';
    $club = '01920000-0000-7000-8000-0000000000c1';
    $user = '01920000-0000-7000-8000-0000000000b1';
    $readers = new HttpClubReaders($this->client, $this->context, messengerSchoolTenant($school));
    $calls = [
        ['canLead', [$user, $club], 'can_lead', 'club_leadership.can_lead', ['actor_id' => $user, 'club_id' => $club]],
        ['isActiveMember', [$user, $club], 'active_member', 'club_membership_reader.is_active_member', ['actor_id' => $user, 'club_id' => $club]],
        ['belongsToSchool', [$club, $school], 'belongs_to_school', 'club_membership_reader.belongs_to_school', [
            'actor_id' => '00000000-0000-0000-0000-000000000000', 'club_id' => $club, 'school_id' => $school,
        ]],
    ];
    foreach ($calls as [$method, $args, $field, $purpose, $payload]) {
        foreach ([true, false] as $answer) {
            // Other facts disagree, so selecting the wrong field cannot satisfy this assertion.
            $facts = ['belongs_to_school' => ! $answer, 'active_member' => ! $answer, 'can_lead' => ! $answer, 'revision' => 7];
            $facts[$field] = $answer;
            $this->double->plan(['school.club_membership.read' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
            $before = count($this->history);
            expect($readers->$method(...$args))->toBe($answer)
                ->and($this->history)->toHaveCount($before + 1);
            $request = $this->history[$before]['request'];
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            expect($request->getMethod())->toBe('POST')
                ->and($request->getUri()->getPath())->toBe('/internal/v1/club-membership/read')
                ->and($body['payload'])->toBe($payload)
                ->and($body['scope'])->toBe(['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $purpose]);
        }
    }
    expect($this->scopes)->toBe(array_fill(0, 6, $school));
});

it('fails closed for every method on unavailable or timeout without retrying', function (string $scenario): void {
    $school = '01920000-0000-7000-8000-0000000000a1';
    $club = '01920000-0000-7000-8000-0000000000c1';
    $user = '01920000-0000-7000-8000-0000000000b1';
    $readers = new HttpClubReaders($this->client, $this->context, messengerSchoolTenant($school));
    $this->double->plan(['school.club_membership.read' => ['scenario' => $scenario]]);
    foreach ([['canLead', [$user, $club]], ['isActiveMember', [$user, $club]], ['belongsToSchool', [$club, $school]]] as [$method, $args]) {
        $before = count($this->history);
        try {
            $readers->$method(...$args);
            test()->fail('Owner failure must deny the messenger gate.');
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('school')
                ->and($e->reason)->toBe($scenario === 'timeout' ? 'wire:timeout:unknown' : 'wire:unavailable:not_applied');
        }
        expect($this->history)->toHaveCount($before + 1);
    }
})->with(['unavailable', 'timeout']);

it('rejects missing or malformed facts rather than treating them as permission', function (array $data): void {
    $school = '01920000-0000-7000-8000-0000000000a1';
    $club = '01920000-0000-7000-8000-0000000000c1';
    $user = '01920000-0000-7000-8000-0000000000b1';
    $readers = new HttpClubReaders($this->client, $this->context, messengerSchoolTenant($school));
    $this->double->plan(['school.club_membership.read' => ['scenario' => 'success', 'data' => $data]]);
    expect(fn () => $readers->canLead($user, $club))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => $readers->isActiveMember($user, $club))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => $readers->belongsToSchool($club, $school))->toThrow(CapabilityUnavailable::class);
})->with([
    'missing result' => [[]],
    'old scalar result' => [['result' => true]],
    'missing can_lead' => [['result' => ['belongs_to_school' => true, 'active_member' => true, 'revision' => 0]]],
    'missing active_member' => [['result' => ['belongs_to_school' => true, 'can_lead' => true, 'revision' => 0]]],
    'missing belongs_to_school' => [['result' => ['active_member' => true, 'can_lead' => true, 'revision' => 0]]],
    'nonboolean fact' => [['result' => ['belongs_to_school' => true, 'active_member' => true, 'can_lead' => 'yes', 'revision' => 0]]],
    'missing revision' => [['result' => ['belongs_to_school' => true, 'active_member' => true, 'can_lead' => true]]],
]);

it('denies an unknown school relation while preserving independent actor facts', function (): void {
    $school = '01920000-0000-7000-8000-0000000000a1';
    $club = '01920000-0000-7000-8000-0000000000c1';
    $user = '01920000-0000-7000-8000-0000000000b1';
    $readers = new HttpClubReaders($this->client, $this->context, messengerSchoolTenant($school));
    $this->double->plan(['school.club_membership.read' => ['scenario' => 'success', 'data' => ['result' => [
        'belongs_to_school' => null, 'active_member' => false, 'can_lead' => true, 'revision' => 0,
    ]]]]);
    expect($readers->canLead($user, $club))->toBeTrue()
        ->and($readers->isActiveMember($user, $club))->toBeFalse()
        ->and(fn () => $readers->belongsToSchool($club, $school))->toThrow(CapabilityUnavailable::class);
});

it('requires a school tenant for actor facts and allows only an explicit school for the relation', function (): void {
    $school = '01920000-0000-7000-8000-0000000000a1';
    $club = '01920000-0000-7000-8000-0000000000c1';
    $user = '01920000-0000-7000-8000-0000000000b1';
    foreach ([messengerSchoolTenant(null), messengerSchoolTenant($school, 'ministry')] as $tenant) {
        $readers = new HttpClubReaders($this->client, $this->context, $tenant);
        expect(fn () => $readers->canLead($user, $club))->toThrow(CapabilityUnavailable::class)
            ->and(fn () => $readers->isActiveMember($user, $club))->toThrow(CapabilityUnavailable::class);
    }
    expect($this->history)->toBe([])->and($this->scopes)->toBe([]);

    $readers = new HttpClubReaders($this->client, $this->context, messengerSchoolTenant(null));
    expect(fn () => $readers->belongsToSchool($club, ''))->toThrow(CapabilityUnavailable::class)
        ->and($this->history)->toBe([]);
    $this->double->plan(['school.club_membership.read' => ['scenario' => 'success', 'data' => ['result' => [
        'belongs_to_school' => true, 'active_member' => false, 'can_lead' => false, 'revision' => 0,
    ]]]]);
    expect($readers->belongsToSchool($club, $school))->toBeTrue()
        ->and($this->history)->toHaveCount(1);
    $body = json_decode((string) $this->history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($body['scope']['type'])->toBe('school')->and($body['scope']['id'])->toBe($school)
        ->and($body['payload']['school_id'])->toBe($school);
});
