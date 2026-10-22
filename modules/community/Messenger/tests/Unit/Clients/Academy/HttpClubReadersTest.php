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
use Messenger\Infrastructure\Clients\School\HttpClubReaders;

/** School club-reader consumer adapter against the school contract double: school scope always, any failure is CapabilityUnavailable. */
function messengerAcademyContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/school')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

function messengerAcademyTenant(?string $school): TenantContext
{
    return new class($school) implements TenantContext
    {
        public function __construct(private readonly ?string $school) {}

        public function key(): TenantKey
        {
            return $this->school === null ? TenantKey::platform() : new TenantKey('school', $this->school);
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
    $catalog = new ContractCatalog(messengerAcademyContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'community',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/msg-acad-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($catalog, $this->double->endpoint());
    $this->scopes = [];
    $this->context = function (string $purpose, ?string $schoolId): CallContext {
        $this->scopes[] = $schoolId;

        return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose]);
    };
});

afterEach(function (): void {
    $this->double->stop();
});

it('asks school in the school scope and fails closed on outage or without a school', function (): void {
    $school = '01920000-0000-7000-8000-0000000000a1';
    $club = '01920000-0000-7000-8000-0000000000c1';
    $user = '01920000-0000-7000-8000-0000000000b1';
    $readers = new HttpClubReaders($this->client, $this->context, messengerAcademyTenant($school));
    $this->double->plan([
        'school.club_leadership.can_lead' => ['scenario' => 'success', 'data' => ['result' => true]],
        'school.club_membership_reader.is_active_member' => ['scenario' => 'success', 'data' => ['result' => false]],
        'school.club_membership_reader.belongs_to_school' => ['scenario' => 'success', 'data' => ['result' => true]],
    ]);
    expect($readers->canLead($user, $club))->toBeTrue()
        ->and($readers->isActiveMember($user, $club))->toBeFalse()
        ->and($readers->belongsToSchool($club, $school))->toBeTrue()
        ->and($this->scopes)->toBe([$school, $school, $school]);

    foreach (['unavailable', 'timeout'] as $scenario) {
        $this->double->plan(['school.club_leadership.can_lead' => ['scenario' => $scenario]]);
        expect(fn () => $readers->canLead($user, $club))->toThrow(CapabilityUnavailable::class);
    }
    $platform = new HttpClubReaders($this->client, $this->context, messengerAcademyTenant(null));
    expect(fn () => $platform->canLead($user, $club))->toThrow(CapabilityUnavailable::class);
});
