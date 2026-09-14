<?php

declare(strict_types=1);

namespace Files\Contracts;

use Files\Domain\Enums\AttachmentKind;
use Files\Domain\Models\File;

interface UploadFile
{
    public function upload(string $disk, string $storageKey, string $originalName, string $mime, int $sizeBytes, AttachmentKind $kind, string $uploadedBy, ?string $schoolId = null): File;
}
