<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Contingent\Infrastructure\Clients\Notifications\HttpNotificationIntent;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

function contingentNotificationContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/notifications')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->catalog = new ContractCatalog(contingentNotificationContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'notifications', 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/contingent-ntf-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->context = fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
        'type' => 'school', 'owner' => 'notifications', 'id' => null, 'purpose' => $purpose,
    ]);
});

afterEach(function (): void {
    $this->double->stop();
});

it('submits an owner intent and fails closed before any notification SQL', function (): void {
    $intentId = '01920000-0000-7000-8000-0000000000a2';
    $this->double->plan([HttpNotificationIntent::OPERATION => ['scenario' => 'success', 'data' => ['result' => ['intent_id' => $intentId]]]]);
    $adapter = new HttpNotificationIntent($this->client, $this->context);
    expect($adapter->submit('enrollment', 'auth-ref', 2, 'enrollment.activated', 1, ['01920000-0000-7000-8000-000000000001'], 'delivery-2'))->toBe($intentId);

    $this->double->plan([HttpNotificationIntent::OPERATION => ['scenario' => 'reject']]);
    expect(fn () => $adapter->submit('enrollment', 'auth-ref', 2, 'enrollment.activated', 1, ['01920000-0000-7000-8000-000000000001'], 'delivery-2'))
        ->toThrow(CapabilityUnavailable::class);
});
