<?php

declare(strict_types=1);

namespace Files\Application\Uploads;

use Files\Application\ScopeTenant;
use Files\Contracts\AttachmentKind;
use Files\Contracts\ConditionalFileWrite;
use Files\Contracts\ConditionalWriteResult;
use Files\Contracts\FileVisibility;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Writes declared bytes onto the files disk and creates one immutable version whose id is the upload id. */
final readonly class AcceptBytes
{
    public function __construct(
        private ConditionalFileWrite $disk,
        private ScopeTenant $scopes,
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
                return $existing;
            }
            if ($upload->expires_at->isPast()) {
                throw new UploadRejected('expired');
            }
            // A retry after a crash between storage and SQL must adopt the original, complete object.
            $key = $this->key($upload->id);
            if ($this->disk->putIfAbsent($key, $bytes, $hash) === ConditionalWriteResult::Conflict409) {
                throw new UploadRejected('immutable');
            }
            $file = DB::transaction(function () use ($upload, $hash, $size, $key): File {
                $locked = UploadIntent::query()->lockForUpdate()->find($upload->id);
                if (! $locked instanceof UploadIntent) {
                    throw new UploadRejected('missing');
                }
                $existing = File::query()->find($locked->id);
                if ($existing instanceof File) {
                    if (! hash_equals((string) $existing->sha256, $hash) || (int) $existing->size_bytes !== $size) {
                        throw new UploadRejected('immutable');
                    }

                    return $existing;
                }
                if (! hash_equals($locked->sha256, $hash) || $size !== (int) $locked->size_bytes) {
                    throw new UploadRejected('mismatch');
                }
                $file = new File;
                $file->forceFill([
                    'id' => $locked->id,
                    'school_id' => $locked->scope_type === 'school' ? $locked->scope_id : null,
                    'uploaded_by' => null,
                    'disk' => 'files',
                    'storage_key' => $key,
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

            return $file;
        });
    }

    private function key(string $uploadId): string
    {
        return 'versions/'.$uploadId;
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
