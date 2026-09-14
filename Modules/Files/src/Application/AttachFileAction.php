<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachFile;
use Files\Contracts\HasAttachment;
use Files\Domain\Models\File;
use LogicException;

final readonly class AttachFileAction implements AttachFile, HasAttachment
{
    public function __construct(private AttachableRegistry $registry) {}

    public function attach(string $fileId, string $attachableType, string $attachableId): File
    {
        if (! $this->registry->has($attachableType)) {
            throw new LogicException("Незарегистрированный тип вложения {$attachableType}.");
        }

        $file = File::query()->findOrFail($fileId);

        if ($file->attachable_type !== null && ($file->attachable_type !== $attachableType || $file->attachable_id !== $attachableId)) {
            throw new LogicException('Файл уже прикреплён к другому носителю.');
        }

        $file->forceFill([
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
        ])->save();

        return $file;
    }

    public function hasAttachment(string $attachableType, string $attachableId): bool
    {
        return File::query()
            ->where(column: 'attachable_type', operator: '=', value: $attachableType)
            ->where(column: 'attachable_id', operator: '=', value: $attachableId)
            ->exists();
    }
}
