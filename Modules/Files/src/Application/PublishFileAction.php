<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\AttachableRegistry;
use Files\Contracts\PublishFile;
use Files\Domain\Enums\FileVisibility;
use Files\Domain\Models\File;
use LogicException;

final readonly class PublishFileAction implements PublishFile
{
    public function __construct(private AttachableRegistry $registry) {}

    public function publish(string $fileId, string $actorId): File
    {
        $file = File::query()->findOrFail($fileId);

        if ($file->attachable_type === null || ! $this->registry->has($file->attachable_type)
            || ! $this->registry->visibilityFor($file->attachable_type)->canPublish(file: $file, actorId: $actorId)) {
            throw new LogicException('Владелец носителя не разрешил публикацию файла.');
        }

        $file->forceFill(['visibility' => FileVisibility::Public])->save();

        return $file;
    }
}
