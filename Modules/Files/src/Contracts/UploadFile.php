<?php

declare(strict_types=1);

namespace Files\Contracts;

interface UploadFile
{
    public function upload(string $disk, string $storageKey, string $originalName, string $mime, int $sizeBytes, AttachmentKind $kind, string $uploadedBy, ?string $schoolId = null): FileData;
}
