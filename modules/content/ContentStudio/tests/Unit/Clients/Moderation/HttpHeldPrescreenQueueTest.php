<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use ContentStudio\Infrastructure\Clients\Moderation\HttpHeldPrescreenQueue;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

/** C5.1 consumer adapter against the moderation contract double (component result, not integration). */
function contentModerationContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/moderation')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->catalog = new ContractCatalog(contentModerationContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'moderation', 'content',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/content-mod-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->scopes = [];
    $this->context = function (string $purpose, ?string $schoolId): CallContext {
        $this->scopes[] = $schoolId;

        return new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $schoolId, 'purpose' => $purpose,
        ]);
    };
});

afterEach(function (): void {
    $this->double->stop();
});

it('hands a held request to the moderation queue in the scope of its school and fails closed', function (): void {
    $queue = new HttpHeldPrescreenQueue($this->client, $this->context);
    $held = ['state' => 'held', 'held_id' => '01920000-0000-7000-8000-0000000000c1', 'unconfigured' => true];
    $this->double->plan([HttpHeldPrescreenQueue::OPERATION => ['scenario' => 'success', 'data' => ['result' => $held]]]);
    $request = ['school_id' => '01920000-0000-7000-8000-0000000000a1', 'surface' => 'school_public', 'content_ref' => 'kb-article-1', 'body' => 'Text',
        'original_body' => 'Text', 'request_id' => 'kb-req-1', 'minor_surface' => true];
    expect($queue->enqueue($request))->toBe($held)
        ->and($this->scopes)->toBe(['01920000-0000-7000-8000-0000000000a1']);

    foreach (['unavailable', 'timeout'] as $scenario) {
        $this->double->plan([HttpHeldPrescreenQueue::OPERATION => ['scenario' => $scenario]]);
        expect(fn () => $queue->enqueue($request))->toThrow(CapabilityUnavailable::class);
    }
});
