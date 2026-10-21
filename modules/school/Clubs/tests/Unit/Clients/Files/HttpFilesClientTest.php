<?php

declare(strict_types=1);

use Clubs\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

function clubsFilesContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/files')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->catalog = new ContractCatalog(clubsFilesContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'files', 'academy',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/clubs-files-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->context = fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
        'type' => 'academy', 'owner' => 'files', 'id' => null, 'purpose' => $purpose,
    ]);
});

afterEach(function (): void {
    $this->double->stop();
});

it('replaces through the files owner contract and fails closed when the call is not ok', function (): void {
    $this->double->plan([HttpFilesReplaceAttachments::OPERATION => ['scenario' => 'success', 'data' => []]]);
    $replace = new HttpFilesReplaceAttachments($this->client, $this->context);
    $replace->replace('club', '01920000-0000-7000-8000-000000000002', ['01920000-0000-7000-8000-000000000001']);

    $this->double->plan([HttpFilesReplaceAttachments::OPERATION => ['scenario' => 'unavailable']]);
    expect(fn () => $replace->replace('club', '01920000-0000-7000-8000-000000000002', []))->toThrow(CapabilityUnavailable::class);
});
