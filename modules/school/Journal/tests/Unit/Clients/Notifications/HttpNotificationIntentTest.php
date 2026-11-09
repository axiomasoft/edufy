<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Journal\Infrastructure\Clients\Notifications\HttpNotificationIntent;

function journalNotificationContracts(): string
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
    $this->catalog = new ContractCatalog(journalNotificationContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'notifications', 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/journal-ntf-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->context = fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
        'type' => 'school', 'owner' => 'notifications', 'id' => null, 'purpose' => $purpose,
    ]);
});

afterEach(function (): void {
    $this->double->stop();
});

it('submits an owner intent and fails closed before any notification SQL', function (): void {
    $intentId = '01920000-0000-7000-8000-0000000000a1';
    $this->double->plan([HttpNotificationIntent::OPERATION => ['scenario' => 'success', 'data' => ['result' => ['intent_id' => $intentId]]]]);
    $adapter = new HttpNotificationIntent($this->client, $this->context);
    expect($adapter->submit('grades', 'auth-ref', 3, 'mark.published', 1, ['01920000-0000-7000-8000-000000000001'], 'delivery-1', true))->toBe($intentId);

    $this->double->plan([HttpNotificationIntent::OPERATION => ['scenario' => 'unavailable']]);
    expect(fn () => $adapter->submit('grades', 'auth-ref', 3, 'mark.published', 1, ['01920000-0000-7000-8000-000000000001'], 'delivery-1', true))
        ->toThrow(CapabilityUnavailable::class);
});
