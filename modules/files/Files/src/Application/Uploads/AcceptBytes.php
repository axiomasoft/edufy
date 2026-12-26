<?php

declare(strict_types=1);

namespace Files\Application\Uploads;

use Closure;
use Files\Application\ScopeTenant;
use Files\Contracts\AttachmentKind;
use Files\Contracts\FileVisibility;
use Files\Contracts\ReadableFileBytes;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Writes declared bytes onto the files disk and creates one immutable version whose id is the upload id. */
final readonly class AcceptBytes
{
    /** @param Closure(UploadIntent, string, Closure(string, string, string): File): File $acceptClean */
    public function __construct(
        private Closure $acceptClean,
        private ScopeTenant $scopes,
        private ReadableFileBytes $legacyBytes,
    ) {}

    public function execute(string $uploadId, string $bytes, string $callerService): File
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Byte intake refuses an ambient transaction.');
        }
        if (strlen($bytes) > CreateUpload::MAX_BYTES) {
            throw new UploadRejected('mismatch');
        }
        $upload = UploadIntent::query()->find($uploadId);
        if (! $upload instanceof UploadIntent || $upload->caller_service !== $callerService) {
            throw new UploadRejected('missing');
        }
        $hash = hash('sha256', $bytes);
        $size = strlen($bytes);

        return $this->scopes->run($upload->scope_type, $upload->scope_id, function () use ($upload, $bytes, $hash, $size): File {
            $existing = File::query()->find($upload->id);
            if (! hash_equals($upload->sha256, $hash) || $size !== (int) $upload->size_bytes) {
                // Never delete bytes already accepted for this immutable upload on a bad retry.
                throw new UploadRejected($existing instanceof File ? 'immutable' : 'mismatch');
            }
            if ($existing instanceof File) {
                return $this->accepted($existing);
            }
            if ($upload->expires_at->isPast()) {
                throw new UploadRejected('expired');
            }
            if ($upload->rejection_reason !== null) {
                throw new UploadRejected($upload->rejection_reason);
            }
            // A pre-CAS writer may have published the immutable object before committing its SQL row.
            $legacyKey = 'versions/'.$upload->id;
            if ($this->legacyBytes->exists($legacyKey)) {
                $stream = $this->legacyBytes->readStream($legacyKey);
                try {
                    $digest = hash_init('sha256');
                    if (hash_update_stream($digest, $stream) !== $size || ! hash_equals($hash, hash_final($digest))) {
                        throw new UploadRejected('immutable');
                    }
                } finally {
                    fclose($stream);
                }
            }

            return ($this->acceptClean)($upload, $bytes, function (string $blobId, string $scanner, string $version) use ($upload, $hash, $size): File {
                $locked = UploadIntent::query()->lockForUpdate()->find($upload->id);
                if (! $locked instanceof UploadIntent) {
                    throw new UploadRejected('missing');
                }
                $existing = File::query()->find($locked->id);
                if ($existing instanceof File) {
                    if (! hash_equals((string) $existing->sha256, $hash) || (int) $existing->size_bytes !== $size) {
                        throw new UploadRejected('immutable');
                    }

                    return $this->accepted($existing);
                }
                if (! hash_equals($locked->sha256, $hash) || $size !== (int) $locked->size_bytes) {
                    throw new UploadRejected('mismatch');
                }
                if ($locked->rejection_reason !== null || $locked->expires_at->isPast()) {
                    throw new UploadRejected($locked->rejection_reason ?? 'expired');
                }
                $file = new File;
                $file->forceFill([
                    'id' => $locked->id,
                    'school_id' => $locked->scope_type === 'school' ? $locked->scope_id : null,
                    'uploaded_by' => null,
                    'disk' => 'files',
                    'storage_key' => 'cas/'.$locked->id,
                    'vaulter_blob_id' => $blobId,
                    'scan_status' => 'clean',
                    'scanned_at' => now(),
                    'scanner_key' => $scanner,
                    'scanner_version' => $version,
                    'original_name' => mb_substr($locked->purpose, 0, 255),
                    'mime' => $locked->content_type,
                    'size_bytes' => $size,
                    'sha256' => $hash,
                    'version_number' => 1,
                    'kind' => $this->kind($locked->content_type),
                    'visibility' => FileVisibility::Private,
                ])->save();

                return $file;
            });
        });
    }

    private function accepted(File $existing): File
    {
        if (! in_array($existing->scan_status, ['clean', 'legacy_grandfathered'], true)) {
            throw new UploadRejected('file_scan_not_clean');
        }

        return $existing;
    }

    private function kind(string $mime): AttachmentKind
    {
        return match (true) {
            str_starts_with($mime, 'image/') => AttachmentKind::Image,
            str_starts_with($mime, 'video/') => AttachmentKind::Video,
            str_starts_with($mime, 'audio/') => AttachmentKind::Audio,
            str_starts_with($mime, 'text/') || $mime === 'application/pdf' => AttachmentKind::Document,
            default => AttachmentKind::Other,
        };
    }
}
