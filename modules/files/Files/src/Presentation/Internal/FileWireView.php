<?php

declare(strict_types=1);

namespace Files\Presentation\Internal;

use DateTimeInterface;
use Files\Contracts\FileData;

/** Wire view of a file. storage_key is an opaque id, never a filesystem path. */
final class FileWireView
{
    /** @return array<string, mixed> */
    public static function file(FileData $file, string $storageKey): array
    {
        return [
            'id' => $file->id,
            'school_id' => $file->schoolId,
            'uploaded_by' => $file->uploadedBy,
            'disk' => 'files',
            'storage_key' => $storageKey,
            'original_name' => $file->originalName,
            'mime' => $file->mime,
            'size_bytes' => $file->sizeBytes,
            'kind' => $file->kind->value,
            'visibility' => $file->visibility->value,
            'attachable_type' => $file->attachableType,
            'attachable_id' => $file->attachableId,
            'expires_at' => self::date($file->expiresAt),
            'retention_hold_until' => self::date($file->retentionHoldUntil),
            'retention_hold_reason' => $file->retentionHoldReason,
        ];
    }

    public static function date(?DateTimeInterface $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return gmdate('Y-m-d\TH:i:s\Z', $value->getTimestamp());
    }
}
