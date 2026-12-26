<?php

declare(strict_types=1);

namespace Files\Application\Downloads;

use Files\Application\Permissions\CanonicalActor;
use Files\Application\ScopeTenant;
use Files\Contracts\FileBytes;
use Files\Contracts\ReadableFileBytes;
use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use RuntimeException;
use Throwable;

/** Re-runs owner permission, accepted version/hash, expiry, and receipt freshness before any bytes leave the disk. */
final readonly class ServeReceipt
{
    public function __construct(
        private DownloadAuthorization $authorization,
        private ScopeTenant $scopes,
        private FileBytes $disk,
        private CanonicalActor $actors,
    ) {}

    public function execute(string $receiptId, string $callerService, ?string $principal): string
    {
        $stream = $this->openStream($this->authorizeForDelivery($receiptId, $callerService, $principal));
        try {
            $bytes = stream_get_contents($stream);
            if ($bytes === false) {
                throw new RuntimeException('Cannot read file byte stream.');
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    public function authorizeForDelivery(string $receiptId, string $callerService, ?string $principal): AuthorizedDownload
    {
        $receipt = DownloadReceipt::query()->find($receiptId);
        if (! $receipt instanceof DownloadReceipt || $receipt->caller_service !== $callerService) {
            throw new DownloadDenied('revoked');
        }
        if ($this->actors->accountId($principal) !== $receipt->actor_account_id) {
            throw new DownloadDenied('revoked');
        }

        return $this->scopes->run($receipt->scope_type, $receipt->scope_id, function () use ($receipt, $principal): AuthorizedDownload {
            $file = File::query()->find($receipt->file_version_id);
            if (! $file instanceof File || $file->bytes_purged_at !== null) {
                throw new DownloadDenied('revoked');
            }
            self::requireClean($file, $receipt->scope_type, $receipt->scope_id);
            $this->authorization->receiptStillValid($receipt, $file, $principal);
            $key = $file->vaulter_blob_id === null ? $file->storage_key : 'cas/'.$file->id;
            if (! $this->disk->exists($key)) {
                throw new DownloadDenied('revoked');
            }

            return new AuthorizedDownload(
                fileId: (string) $file->id,
                storageKey: $key,
                mime: (string) $file->mime,
                sizeBytes: (int) $file->size_bytes,
                sha256: $file->sha256,
                localAccelPath: $file->vaulter_blob_id === null && $this->disk instanceof ReadableFileBytes ? $this->disk->localAccelPath($key) : null,
            );
        });
    }

    public static function requireClean(File $file, string $scopeType, ?string $scopeId): void
    {
        if (! in_array($file->scan_status, ['clean', 'legacy_grandfathered'], true)) {
            throw new DownloadDenied('file_scan_not_clean');
        }
        if ($file->vaulter_blob_id !== null && ! UploadIntent::query()->whereKey($file->id)
            ->where('scope_type', $scopeType)->where('scope_id', $scopeId)->exists()) {
            throw new DownloadDenied('revoked');
        }
    }

    /** @return resource */
    public function openStream(AuthorizedDownload $download)
    {
        if ($this->disk instanceof ReadableFileBytes) {
            if ($download->storageKey === 'cas/'.$download->fileId) {
                $intent = UploadIntent::query()->findOrFail($download->fileId);

                return $this->scopes->run($intent->scope_type, $intent->scope_id, fn () => $this->disk->readStream($download->storageKey));
            }

            return $this->disk->readStream($download->storageKey);
        }

        // Preserve support for existing FileBytes doubles.
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Cannot open file byte stream.');
        }
        try {
            $bytes = $this->disk->get($download->storageKey);
            if (fwrite($stream, $bytes) !== strlen($bytes) || ! rewind($stream)) {
                throw new RuntimeException('Cannot prepare file byte stream.');
            }
        } catch (Throwable $error) {
            fclose($stream);

            throw $error;
        }

        return $stream;
    }
}
