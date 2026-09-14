<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\UploadFile;
use Files\Domain\Enums\AttachmentKind;
use Files\Domain\Enums\ScanStatus;
use Files\Domain\Models\File;
use InvalidArgumentException;
use Platform\Contracts\TenantContext;

final readonly class UploadFileAction implements UploadFile
{
    public function __construct(private TenantContext $tenant) {}

    public function upload(string $disk, string $storageKey, string $originalName, string $mime, int $sizeBytes, AttachmentKind $kind, string $uploadedBy, ?string $schoolId = null): File
    {
        if ($disk === '' || $storageKey === '' || $originalName === '' || $mime === '' || $sizeBytes < 0) {
            throw new InvalidArgumentException('Метаданные загружаемого файла некорректны.');
        }

        $resolvedSchoolId = $schoolId ?? $this->tenant->schoolId();
        $this->tenant->assertSchool($resolvedSchoolId);

        return File::query()->create(attributes: [
            'school_id' => $resolvedSchoolId,
            'uploaded_by' => $uploadedBy,
            'disk' => $disk,
            'storage_key' => $storageKey,
            'original_name' => $originalName,
            'mime' => $mime,
            'size_bytes' => $sizeBytes,
            'kind' => $kind,
            'scan_status' => ScanStatus::Pending,
        ]);
    }
}
