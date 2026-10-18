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

it('returns the identity answers', function (): void {
    $this->double->plan([
        'identity.account_reader.exists' => ['scenario' => 'success', 'data' => ['result' => true]],
        'identity.account_reader.is_platform_administrator' => ['scenario' => 'success', 'data' => ['result' => false]],
        'identity.account_reader.notification_recipient_ids' => ['scenario' => 'success', 'data' => ['result' => [GOV_IDENTITY_USER]]],
        'identity.platform_administrator_directory.administrator_ids' => ['scenario' => 'success', 'data' => ['result' => [GOV_IDENTITY_USER]]],
    ]);

    expect($this->reader->exists(GOV_IDENTITY_USER))->toBeTrue()
        ->and($this->reader->isPlatformAdministrator(GOV_IDENTITY_USER))->toBeFalse()
        ->and($this->reader->notificationRecipientIds([GOV_IDENTITY_USER, GOV_IDENTITY_USER]))->toBe([GOV_IDENTITY_USER])
        ->and($this->reader->administratorIds())->toBe([GOV_IDENTITY_USER])
        ->and($this->reader->notificationRecipientIds([]))->toBe([]);
});

it('fails closed on a malformed answer', function (): void {
    $this->double->plan(['identity.platform_administrator_directory.administrator_ids' => ['scenario' => 'success', 'data' => ['result' => [7]]]]);

    expect(fn () => $this->reader->administratorIds())->toThrow(CapabilityUnavailable::class);
});

it('fails closed when identity does not answer', function (string $scenario, array $extra): void {
    $this->double->plan(['identity.account_reader.exists' => ['scenario' => $scenario, ...$extra]]);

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
