<?php

declare(strict_types=1);

namespace Files\Application\Uploads;

use Files\Application\ScopeTenant;
use Files\Contracts\AttachmentKind;
use Files\Contracts\FileBytes;
use Files\Contracts\FileVisibility;
use Files\Contracts\ScanScheduler;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Writes declared bytes onto the files disk and creates one immutable version whose id is the upload id. */
final readonly class AcceptBytes
{
    public function __construct(
        private FileBytes $disk,
        private ScopeTenant $scopes,
        private ScanScheduler $scans,
    ) {}

    public function execute(string $uploadId, string $bytes, string $callerService): File
    {
        if (strlen($bytes) > CreateUpload::MAX_BYTES) {
            throw new UploadRejected('mismatch');
        }
        $upload = UploadIntent::query()->find($uploadId);
        if (! $upload instanceof UploadIntent || $upload->caller_service !== $callerService) {
            throw new UploadRejected('missing');
        }
        if ($upload->expires_at->isPast()) {
            throw new UploadRejected('expired');
        }
        $hash = hash('sha256', $bytes);
        $size = strlen($bytes);

        return $this->scopes->run($upload->scope_type, $upload->scope_id, function () use ($upload, $bytes, $hash, $size): File {
            $file = DB::transaction(function () use ($upload, $bytes, $hash, $size): File {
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
                    $this->disk->delete($this->key($locked->id));

                    throw new UploadRejected('mismatch');
                }
                $key = $this->key($locked->id);
                $this->disk->put($key, $bytes);
                try {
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
                        'scan_revision' => 0,
                        'kind' => $this->kind($locked->content_type),
                        'scan_status' => ScanStatus::Pending,
                        'visibility' => FileVisibility::Private,
                    ])->save();
                } catch (Throwable $e) {
                    $this->disk->delete($key);

                    throw $e;
                }
                $schoolId = $file->school_id;
                DB::afterCommit(function () use ($file, $schoolId): void {
                    $this->scans->schedule($file->id, $schoolId);
                });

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
