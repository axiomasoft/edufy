<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Testing\DoubleServer;
use Government\Application\Vetting\PreparedAttachmentInput;
use Government\Infrastructure\Clients\Files\HttpFilesReplaceAttachments;
use Government\Infrastructure\Clients\Files\HttpFilesResolveDownload;

function governmentFilesContracts(): string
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
    $this->catalog = new ContractCatalog(governmentFilesContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'files', 'government',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/government-files-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->context = fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
        'type' => 'government', 'owner' => 'files', 'id' => null, 'purpose' => $purpose,
    ]);
});

afterEach(function (): void {
    $this->double->stop();
});

it('resolves a download into the local DTO and returns null when files denies it', function (): void {
    $this->double->plan([HttpFilesResolveDownload::OPERATION => ['scenario' => 'success']]);
    $file = (new HttpFilesResolveDownload($this->client, $this->context))->resolve('01920000-0000-7000-8000-000000000001', '01920000-0000-7000-8000-000000000002');
    expect($file)->not->toBeNull()->and($file->storageKey)->not->toContain('/');

    $this->double->plan([HttpFilesResolveDownload::OPERATION => ['scenario' => 'success', 'data' => ['result' => null]]]);
    expect((new HttpFilesResolveDownload($this->client, $this->context))->resolve('missing', '01920000-0000-7000-8000-000000000002'))->toBeNull();
});

it('fails closed on replace and download when the wire call is not ok', function (): void {
    $this->double->plan([
        HttpFilesReplaceAttachments::OPERATION => ['scenario' => 'reject'],
        HttpFilesResolveDownload::OPERATION => ['scenario' => 'unavailable'],
    ]);
    expect(fn () => (new HttpFilesReplaceAttachments($this->client, $this->context))->replace('case', '01920000-0000-7000-8000-000000000002', []))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => (new HttpFilesResolveDownload($this->client, $this->context))->resolve('01920000-0000-7000-8000-000000000001', '01920000-0000-7000-8000-000000000002'))
        ->toThrow(CapabilityUnavailable::class);
});

it('binds the preparation intent to the Files command hash without tracing or credentials', function (): void {
    $kernel = new WireKernel($this->catalog, 'files', new CredentialStore('files', [], false),
        new HandlerRegistry($this->catalog, 'files'), new InMemoryIdempotencyRegistry);
    $versions = [CallContext::uuid(), CallContext::uuid()];
    $verification = CallContext::uuid();
    $ministry = CallContext::uuid();
    $expected = PreparedAttachmentInput::hash($versions, $verification, $ministry, 7);

    foreach ([null, 'short-lived-reviewer-credential'] as $credential) {
        $envelope = (new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['purpose' => 'attachments.prepare', 'id' => $ministry, 'owner' => 'files', 'type' => 'ministry'],
            $credential, expectedRevision: 7))->envelope([
                'target_id' => $verification, 'target_type' => 'ministry_staff_verification', 'file_version_ids' => $versions,
            ], true);
        $decoded = json_decode(json_encode($envelope, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($expected, $kernel->inputHash($this->catalog->operation('files.attachments.prepare'), $decoded));
    }
});

it('binds the preparation hash to exact versions verification ministry and revision', function (): void {
    $versions = [CallContext::uuid(), CallContext::uuid()];
    $verification = CallContext::uuid();
    $ministry = CallContext::uuid();
    $expected = PreparedAttachmentInput::hash($versions, $verification, $ministry, 7);

    $this->assertNotSame($expected, PreparedAttachmentInput::hash(array_reverse($versions), $verification, $ministry, 7));
    $this->assertNotSame($expected, PreparedAttachmentInput::hash([$versions[0]], $verification, $ministry, 7));
    $this->assertNotSame($expected, PreparedAttachmentInput::hash($versions, CallContext::uuid(), $ministry, 7));
    $this->assertNotSame($expected, PreparedAttachmentInput::hash($versions, $verification, CallContext::uuid(), 7));
    $this->assertNotSame($expected, PreparedAttachmentInput::hash($versions, $verification, $ministry, 8));
});
