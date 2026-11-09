<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachableVisibility (owner: files); owner integration pending. */
interface AttachableVisibility
{
    public function canView(FileData $file, string $actorId): bool;

    public function canPublish(FileData $file, string $actorId): bool;
}
