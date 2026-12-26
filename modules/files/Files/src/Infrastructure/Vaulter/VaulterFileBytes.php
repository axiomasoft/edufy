<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use Files\Application\Downloads\DownloadDenied;
use Files\Contracts\FileBytes;
use Files\Contracts\ReadableFileBytes;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Files\Infrastructure\Storage\FilesDisk;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;

/** cas/<file UUID> addresses an owner reference, never a shared physical object. */
final readonly class VaulterFileBytes implements ReadableFileBytes
{
    public function __construct(
        private FilesDisk $legacy,
        private BlobStore $blobs,
        private BlobPins $pins,
        private VaulterDatabase $database,
        private EdufyVaulterTenantResolver $tenants,
    ) {}

    public function put(string $key, string $bytes): void
    {
        if ($this->fileId($key) !== null) {
            throw new LogicException('CAS bytes require an upload intent.');
        }
        $this->legacy->put($key, $bytes);
    }

    public function get(string $key): string
    {
        $stream = $this->readStream($key);
        try {
            $bytes = stream_get_contents($stream);

            return $bytes !== false ? $bytes : throw new RuntimeException('Cannot read file bytes.');
        } finally {
            fclose($stream);
        }
    }

    public function readStream(string $key)
    {
        $id = $this->fileId($key);
        if ($id === null) {
            return $this->legacy->readStream($key);
        }
        $file = File::query()->findOrFail($id);
        if ($file->storage_key !== $key || $file->vaulter_blob_id === null || $file->bytes_purged_at !== null || $file->scan_status !== 'clean') {
            throw new DownloadDenied('file_scan_not_clean');
        }
        $intent = UploadIntent::query()->findOrFail($id);
        $stream = $this->tenants->forIntent($intent, fn () => $this->database->transaction(
            fn () => $this->blobs->read($file->vaulter_blob_id)
        ));
        if (! is_resource($stream)) {
            throw new DownloadDenied('missing_bytes');
        }
        // Verify the actual plaintext before releasing any of it. Spill to a private temp file for large uploads.
        $verified = fopen('php://temp/maxmemory:262144', 'w+b');
        try {
            if ($verified === false) {
                throw new RuntimeException('Cannot open verification stream.');
            }
            $digest = hash_init('sha256');
            $size = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($stream)) || fwrite($verified, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Incomplete file stream.');
                }
                hash_update($digest, $chunk);
                $size += strlen($chunk);
            }
            if ($size !== $file->size_bytes || ! hash_equals($file->sha256, hash_final($digest)) || ! rewind($verified)) {
                throw new DownloadDenied('file_integrity_failed');
            }

            return $verified;
        } catch (Throwable $error) {
            if (is_resource($verified)) {
                fclose($verified);
            }
            throw $error;
        } finally {
            fclose($stream);
        }
    }

    public function localAccelPath(string $key): ?string
    {
        return $this->fileId($key) === null ? $this->legacy->localAccelPath($key) : null;
    }

    public function exists(string $key): bool
    {
        $id = $this->fileId($key);
        if ($id === null) {
            return $this->legacy->exists($key);
        }
        $file = File::query()->whereKey($id)->where('storage_key', $key)->whereNull('bytes_purged_at')->first();
        if ($file?->vaulter_blob_id === null) {
            return false;
        }
        $intent = UploadIntent::query()->findOrFail($id);

        return $this->tenants->forIntent($intent, fn () => $this->database->transaction(function () use ($file): bool {
            $pinned = $this->database->connection()->table('v_blob_references')
                ->where('blob_id', $file->vaulter_blob_id)->where('owner_type', VaulterFileCustody::PIN_OWNER)
                ->where('reference_key', $file->id)->exists();
            if (! $pinned) {
                return false;
            }
            $stream = $this->blobs->read($file->vaulter_blob_id);
            if (! is_resource($stream)) {
                return false;
            }
            fclose($stream);

            return true;
        }));
    }

    public function delete(string $key): void
    {
        $id = $this->fileId($key);
        if ($id === null) {
            $this->legacy->delete($key);

            return;
        }
        // The retention runner can delete through FileBytes too. Keep the owner -> blob lock order.
        $this->tenants->forIntent(UploadIntent::query()->findOrFail($id), fn () => $this->database->transaction(function () use ($id, $key): void {
            $file = File::query()->whereKey($id)->where('storage_key', $key)->lockForUpdate()->firstOrFail();
            $this->pins->unpin($file->vaulter_blob_id, VaulterFileCustody::PIN_OWNER, $id);
        }));
    }

    /** Older Laravel uploads may name a disk other than the canonical FilesDisk. */
    public function legacyDisk(string $name): FileBytes
    {
        if ($name === FilesDisk::CANONICAL_DISK || $name === $this->legacy->diskName()) {
            return $this->legacy;
        }

        return new class(Storage::disk($name)) implements FileBytes
        {
            public function __construct(private readonly Filesystem $disk) {}

            public function exists(string $key): bool
            {
                return $this->disk->exists($key);
            }

            public function get(string $key): string
            {
                return $this->disk->get($key) ?? throw new RuntimeException('Historical file is missing.');
            }

            public function put(string $key, string $bytes): void
            {
                if (! $this->disk->put($key, $bytes)) {
                    throw new RuntimeException('Cannot write historical file.');
                }
            }

            public function delete(string $key): void
            {
                if ($this->exists($key) && (! $this->disk->delete($key) || $this->exists($key))) {
                    throw new RuntimeException('Cannot erase historical file.');
                }
            }
        };
    }

    private function fileId(string $key): ?string
    {
        return str_starts_with($key, 'cas/') && Str::isUuid(substr($key, 4)) ? substr($key, 4) : null;
    }
}
