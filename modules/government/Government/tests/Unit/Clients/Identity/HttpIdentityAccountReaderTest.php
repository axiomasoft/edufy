<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Government\Infrastructure\Clients\Identity\HttpIdentityAccountReader;

/** Identity consumer adapter against the identity contract double: online account facts for vetting, fail closed. */
const GOV_IDENTITY_USER = '01920000-0000-7000-8000-0000000009a1';

function governmentIdentityContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/identity')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog(governmentIdentityContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'identity', 'government',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/government-identity-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->reader = new HttpIdentityAccountReader(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3]),
        fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose]));
});

afterEach(function (): void {
    $this->double->stop();
});

function govPrincipal(bool $admin): array
{
    return ['account_id' => GOV_IDENTITY_USER, 'exists' => true, 'canonical_id' => GOV_IDENTITY_USER, 'history_ids' => [GOV_IDENTITY_USER], 'status' => 'active',
        'writable' => true, 'platform_administrator' => $admin, 'notifiable' => true, 'age' => ['years' => null, 'band' => null, 'minor' => null]];
}

it('returns the identity answers', function (): void {
    $this->double->plan([
        'identity.principal.resolve' => ['scenario' => 'success', 'data' => ['result' => ['accounts' => [govPrincipal(false)]]]],
        'identity.global_grants.holders' => ['scenario' => 'success', 'data' => ['result' => ['actor_ids' => [GOV_IDENTITY_USER], 'next_after_id' => null]]],
    ]);

    expect($this->reader->exists(GOV_IDENTITY_USER))->toBeTrue()
        ->and($this->reader->isPlatformAdministrator(GOV_IDENTITY_USER))->toBeFalse()
        ->and($this->reader->administratorIds())->toBe([GOV_IDENTITY_USER]);
});

it('fails closed on an answer about another account', function (): void {
    $this->double->plan(['identity.principal.resolve' => ['scenario' => 'success', 'data' => ['result' => ['accounts' => [array_replace(govPrincipal(false), ['account_id' => '01920000-0000-7000-8000-0000000009a2'])]]]]]);

    expect(fn () => $this->reader->exists(GOV_IDENTITY_USER))->toThrow(CapabilityUnavailable::class);
});

it('fails closed when identity does not answer', function (string $scenario, array $extra): void {
    $this->double->plan(['identity.principal.resolve' => ['scenario' => $scenario, ...$extra]]);

    try {
        $this->reader->exists(GOV_IDENTITY_USER);
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $e) {
        expect($e->owner)->toBe('identity');
    }
})->with([
    'unavailable' => ['unavailable', []],
    'reject' => ['reject', []],
    'timeout' => ['timeout', ['delay_ms' => 900]],
]);
