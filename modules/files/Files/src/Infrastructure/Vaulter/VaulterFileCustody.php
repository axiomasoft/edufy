<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use Closure;
use DateTimeImmutable;
use DomainException;
use Files\Application\Uploads\UploadRejected;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StagedObject;
use Vaulter\Media\Enums\Cas\ScanVerdict;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\ValueObjects\Operations\ScopeRef;

/** Internal CAS custody only; Files continues to own att_* versions, authorization and K2. */
final readonly class VaulterFileCustody
{
    public const string PIN_OWNER = 'files.att_file';

    public function __construct(
        private ContentStore $store,
        private string $disk,
        private BlobStore $blobs,
        private BlobPins $pins,
        private VaulterDatabase $database,
        private EdufyVaulterTenantResolver $tenant,
        private ContentScanner $scanner,
    ) {}

    /** @param Closure(string, string, string): File $persist inserts the owner row under the intent lock */
    public function accept(UploadIntent $intent, string $bytes, Closure $persist): File
    {
        if ($this->database->connection() !== DB::connection() || DB::transactionLevel() !== 0) {
            throw new DomainException('Files custody requires the owner connection outside a transaction.');
        }

        return $this->tenant->forIntent($intent, function () use ($intent, $bytes, $persist): File {
            $tenant = $this->tenant->current();
            $scope = BlobScope::tenant($tenant);
            for ($attempt = 1; ; $attempt++) {
                $staged = $this->stage($bytes);
                try {
                    if (! hash_equals($intent->sha256, $staged->sha256()) || $intent->size_bytes !== $staged->sizeBytes()) {
                        throw new UploadRejected('mismatch');
                    }
                    $version = $this->scan($staged, $intent, $tenant, $scope);
                    $blob = $this->blobs->commitStaged($staged, $scope, $this->disk);

                    return $this->database->transaction(function () use ($blob, $persist, $version): File {
                        $file = $persist($blob->id, $this->scanner->key(), $version);
                        if ($file->wasRecentlyCreated) {
                            $this->pins->pin($blob, self::PIN_OWNER, $file->id);
                        }

                        return $file;
                    });
                } catch (BlobUnavailableException $error) {
                    if ($attempt === 2) {
                        throw $error;
                    }
                } finally {
                    $staged->discard();
                }
            }
        });
    }

    private function stage(string $bytes): StagedObject
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Cannot open upload stream.');
        }
        try {
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! rewind($stream)) {
                throw new RuntimeException('Cannot stage complete upload.');
            }

            return $this->store->stage($stream);
        } finally {
            fclose($stream);
        }
    }

    private function scan(StagedObject $staged, UploadIntent $intent, string $tenant, BlobScope $scope): string
    {
        $stream = $staged->readStream();
        try {
            $version = $this->scanner->version();
            $result = $this->scanner->scan(new ScanInput(
                stream: $stream, revisionId: $intent->id, blobId: $staged->sha256(), driveId: 'att_files',
                tenantId: $tenant, scopeKey: $scope->key(), sha256: $staged->sha256(), size: $staged->sizeBytes(),
                detectedMime: $intent->content_type, scannerVersion: $version, policyVersion: 'files-v1',
                deadline: new DateTimeImmutable('+60 seconds'),
            ));
        } catch (RuntimeException $error) {
            throw new FileScannerUnavailable(null, 'scanner_unavailable', $error);
        } finally {
            fclose($stream);
        }
        if ($result->verdict === ScanVerdict::Infected) {
            DB::transaction(function () use ($intent): void {
                $locked = UploadIntent::query()->lockForUpdate()->findOrFail($intent->id);
                if (! File::query()->whereKey($locked->id)->exists()) {
                    $locked->forceFill(['rejection_reason' => 'virus_detected'])->save();
                }
            });
            throw new UploadRejected('virus_detected');
        }
        if ($result->verdict !== ScanVerdict::Clean) {
            throw new FileScannerUnavailable(null, $result->reason ?? 'scanner_unavailable');
        }

        return $version;
    }

    /** The owner supplies Vaulter's canonical tenant/digest key; the digest is also the opaque blob id. */
    public function stageAndVerifyBytes(string $bytes, string $expectedSha256, string $scopeId, string $storageKey): ImmutableContentIdentity
    {
        if (DB::transactionLevel() > 0) {
            throw new DomainException('File bytes must be staged outside a SQL transaction.');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedSha256) !== 1) {
            throw new DomainException('Expected SHA-256 must be a lowercase hex digest.');
        }

        $scope = new ScopeRef(kind: 'tenant', id: $scopeId);
        $blobScope = BlobScope::tenant($scope->id);
        if ($storageKey !== $this->store->keyFor($blobScope, $expectedSha256)) {
            throw new DomainException('Storage key must be the canonical tenant CAS key.');
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to open the file bytes stream.');
        }
        $staged = null;

        try {
            if (fwrite($stream, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Unable to stage all file bytes.');
            }
            $staged = $this->store->stage($stream);
            if (! hash_equals($expectedSha256, $staged->sha256()) || $staged->sizeBytes() !== strlen($bytes)) {
                throw new DomainException('Staged file bytes do not match the expected SHA-256 and size.');
            }

            $this->store->promote($staged, $storageKey, $this->disk);
            // promote() can reuse an existing object. Verify it before issuing an immutable identity.
            $stored = $this->store->get($storageKey, $this->disk);
            if (! is_resource($stored)) {
                throw new RuntimeException('Unable to read the promoted file bytes.');
            }
            try {
                $hash = hash_init('sha256');
                $size = hash_update_stream($hash, $stored);
                $sha256 = hash_final($hash);
            } finally {
                fclose($stored);
            }
            if (! hash_equals($expectedSha256, $sha256) || $size !== $staged->sizeBytes()) {
                throw new DomainException('Stored file bytes do not match the verified SHA-256 and size.');
            }

            return new ImmutableContentIdentity(
                blobId: $staged->sha256(), scopeKey: $blobScope->key(), disk: $this->disk,
                storageKey: $storageKey, storageVersion: null, sha256: $staged->sha256(), size: $staged->sizeBytes(),
            );
        } finally {
            $staged?->discard();
            fclose($stream);
        }
    }
}

final class FileScannerUnavailable extends ServiceUnavailableHttpException {}
