<?php

declare(strict_types=1);

namespace Files\Application;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Contracts\AttachmentKind;
use Files\Contracts\FileData;
use Files\Contracts\FileVisibility;
use Files\Contracts\ScanStatus;
use Files\Contracts\UploadFile as UploadFileContract;
use Files\Domain\Models\File;
use InvalidArgumentException;

final readonly class UploadFile implements UploadFileContract
{
    public function __construct(private TenantContext $tenant) {}

    public function upload(string $disk, string $storageKey, string $originalName, string $mime, int $sizeBytes, AttachmentKind $kind, string $uploadedBy, ?string $schoolId = null): FileData
    {
        if ($disk === '' || $storageKey === '' || $originalName === '' || $mime === '' || $sizeBytes < 0) {
            throw new InvalidArgumentException('Метаданные загружаемого файла некорректны.');
        }

        $resolvedSchoolId = $schoolId ?? $this->tenant->key()->storedId();
        TenantKey::assertColumn($this->tenant, $resolvedSchoolId);

        $file = new File;
        $file->forceFill([
            'school_id' => $resolvedSchoolId,
            'uploaded_by' => $uploadedBy,
            'disk' => $disk,
            'storage_key' => $storageKey,
            'original_name' => $originalName,
            'mime' => $mime,
            'size_bytes' => $sizeBytes,
            'kind' => $kind,
            'scan_status' => ScanStatus::Pending,
            'visibility' => FileVisibility::Participants,
        ])->save();

        return $file->toData();
    }
}
