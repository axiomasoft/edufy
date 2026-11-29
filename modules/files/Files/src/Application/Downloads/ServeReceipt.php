<?php

declare(strict_types=1);

namespace Files\Application\Downloads;

use Files\Application\Permissions\CanonicalActor;
use Files\Application\ScopeTenant;
use Files\Contracts\FileBytes;
use Files\Contracts\ReadableFileBytes;
use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;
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
            $this->authorization->receiptStillValid($receipt, $file, $principal);
            if (! $this->disk->exists($file->storage_key)) {
                throw new DownloadDenied('revoked');
            }

            return new AuthorizedDownload(
                fileId: (string) $file->id,
                storageKey: (string) $file->storage_key,
                mime: (string) $file->mime,
                sizeBytes: (int) $file->size_bytes,
                sha256: $file->sha256,
                localAccelPath: $this->disk instanceof ReadableFileBytes ? $this->disk->localAccelPath($file->storage_key) : null,
            );
        });
    }

    /** @return resource */
    public function openStream(AuthorizedDownload $download)
    {
        if ($this->disk instanceof ReadableFileBytes) {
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
