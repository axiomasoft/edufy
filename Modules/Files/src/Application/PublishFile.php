<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\AttachableRegistry;
use Files\Contracts\FileData;
use Files\Contracts\FileVisibility;
use Files\Contracts\PublishFile as PublishFileContract;
use Files\Domain\Models\File;
use LogicException;

final readonly class PublishFile implements PublishFileContract
{
    public function __construct(private AttachableRegistry $registry) {}

    public function publish(string $fileId, string $actorId): FileData
    {
        $file = File::query()->findOrFail($fileId);
        $fact = $file->toData();

        if ($file->attachable_type === null || ! $this->registry->has($file->attachable_type)
            || ! $this->registry->visibilityFor($file->attachable_type)->canPublish(file: $fact, actorId: $actorId)) {
            throw new LogicException('Владелец носителя не разрешил публикацию файла.');
        }

        $file->forceFill(['visibility' => FileVisibility::Public])->save();

        return $file->toData();
    }
}
