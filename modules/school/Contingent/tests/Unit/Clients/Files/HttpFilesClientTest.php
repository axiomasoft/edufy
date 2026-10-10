<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Contingent\Infrastructure\Clients\Files\HttpFilesAttachFile;
use Contingent\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

function contingentFilesContracts(): string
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
    $this->catalog = new ContractCatalog(contingentFilesContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'files', 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/contingent-files-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->context = fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
        'type' => 'school', 'owner' => 'files', 'id' => null, 'purpose' => $purpose,
    ]);
});

afterEach(function (): void {
    $this->double->stop();
});

it('maps attach and fails closed when files is not ok', function (): void {
    $this->double->plan([HttpFilesAttachFile::OPERATION => ['scenario' => 'success']]);
    $file = (new HttpFilesAttachFile($this->client, $this->context))->attach('01920000-0000-7000-8000-000000000001', 'order', '01920000-0000-7000-8000-000000000002');
    expect($file->storageKey)->not->toBe('');

    $this->double->plan([HttpFilesAttachFile::OPERATION => ['scenario' => 'unavailable']]);
    expect(fn () => (new HttpFilesAttachFile($this->client, $this->context))->attach('01920000-0000-7000-8000-000000000001', 'order', '01920000-0000-7000-8000-000000000002'))
        ->toThrow(CapabilityUnavailable::class);
});

it('replaces through the owner contract and fails closed on reject', function (): void {
    $this->double->plan([HttpFilesReplaceAttachments::OPERATION => ['scenario' => 'success', 'data' => []]]);
    $replace = new HttpFilesReplaceAttachments($this->client, $this->context);
    $replace->replace('order', '01920000-0000-7000-8000-000000000002', ['01920000-0000-7000-8000-000000000001']);

    $this->double->plan([HttpFilesReplaceAttachments::OPERATION => ['scenario' => 'reject']]);
    expect(fn () => $replace->replace('order', '01920000-0000-7000-8000-000000000002', []))->toThrow(CapabilityUnavailable::class);
});
