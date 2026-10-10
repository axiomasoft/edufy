<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Journal\Infrastructure\Clients\Files\HttpFilesArchiveAttachments;
use Journal\Infrastructure\Clients\Files\HttpFilesAttachFile;
use Journal\Infrastructure\Clients\Files\HttpFilesHasAttachment;

function journalFilesContracts(): string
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
    $this->catalog = new ContractCatalog(journalFilesContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'files', 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/journal-files-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->context = fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
        'type' => 'school', 'owner' => 'files', 'id' => null, 'purpose' => $purpose,
    ]);
});

afterEach(function (): void {
    $this->double->stop();
});

it('maps an attach answer and fails closed before any owner SQL', function (): void {
    $this->double->plan([HttpFilesAttachFile::OPERATION => ['scenario' => 'success']]);
    $file = (new HttpFilesAttachFile($this->client, $this->context))->attach('01920000-0000-7000-8000-000000000001', 'note', '01920000-0000-7000-8000-000000000002');
    expect($file->id)->not->toBe('');

    $this->double->plan([HttpFilesAttachFile::OPERATION => ['scenario' => 'unavailable']]);
    expect(fn () => (new HttpFilesAttachFile($this->client, $this->context))->attach('01920000-0000-7000-8000-000000000001', 'note', '01920000-0000-7000-8000-000000000002'))
        ->toThrow(CapabilityUnavailable::class);
});

it('reads has-attachment and fails closed on reject, stale and timeout', function (string $scenario): void {
    $this->double->plan([HttpFilesHasAttachment::OPERATION => ['scenario' => $scenario, 'delay_ms' => 900]]);
    $reader = new HttpFilesHasAttachment(new WireClient($this->catalog, $this->double->endpoint(), ['default' => 0.3, 'connect' => 0.5]), $this->context);
    expect(fn () => $reader->hasAttachment('note', '01920000-0000-7000-8000-000000000002'))->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'stale', 'timeout', 'unavailable']);

it('archives through the owner contract and fails closed when the call is not ok', function (): void {
    $this->double->plan([
        HttpFilesArchiveAttachments::ARCHIVE => ['scenario' => 'success', 'data' => []],
        HttpFilesArchiveAttachments::ARCHIVE_FILE => ['scenario' => 'success', 'data' => ['result' => true]],
        HttpFilesArchiveAttachments::RELEASE => ['scenario' => 'success', 'data' => ['result' => false]],
    ]);
    $archive = new HttpFilesArchiveAttachments($this->client, $this->context);
    $archive->archive('note', '01920000-0000-7000-8000-000000000002');
    expect($archive->archiveFileIfArchived('note', '01920000-0000-7000-8000-000000000002', '01920000-0000-7000-8000-000000000001'))->toBeTrue()
        ->and($archive->releaseExpired('note', '01920000-0000-7000-8000-000000000002'))->toBeFalse();

    $this->double->plan([HttpFilesArchiveAttachments::ARCHIVE => ['scenario' => 'reject']]);
    expect(fn () => $archive->archive('note', '01920000-0000-7000-8000-000000000002'))->toThrow(CapabilityUnavailable::class);
});
