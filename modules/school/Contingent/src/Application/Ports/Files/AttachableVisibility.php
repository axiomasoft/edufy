<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachableVisibility (owner: files); owning Files protocol pending. */
interface AttachableVisibility
{
    public function canView(FileData $file, string $actorId): bool;

    public function canPublish(FileData $file, string $actorId): bool;
}
