<?php

declare(strict_types=1);

namespace Files\Application;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Contracts\AttachmentKind;
use Files\Contracts\FileData;
use Files\Contracts\FileVisibility;
use Files\Contracts\UploadFile as UploadFileContract;
use Files\Domain\Models\File;
use InvalidArgumentException;

final readonly class UploadFile implements UploadFileContract
{
    public function __construct(private TenantContext $tenant) {}

    public function upload(string $disk, string $storageKey, string $originalName, string $mime, int $sizeBytes, AttachmentKind $kind, string $uploadedBy, ?string $schoolId = null): FileData
    {
        if ($disk === '' || $storageKey === '' || $originalName === '' || $mime === '' || $sizeBytes < 0 || self::escapesRoot($storageKey)) {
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
            'visibility' => FileVisibility::Participants,
        ])->save();

        return $file->toData();
    }

    private static function escapesRoot(string $key): bool
    {
        if (str_contains($key, "\0") || preg_match('/^[a-z]:/i', $key) === 1 || str_starts_with($key, '/') || str_starts_with($key, '\\')) {
            return true;
        }
        foreach (preg_split('/[\\\\\\/]/', $key) ?: [] as $segment) {
            if ($segment === '.' || $segment === '..') {
                return true;
            }
        }

        return false;
    }
}
