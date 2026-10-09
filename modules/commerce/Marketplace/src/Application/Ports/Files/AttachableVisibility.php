<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachableVisibility (owner: files); disposition pending:B3.2 (A2.4). */
interface AttachableVisibility
{
    public function canView(FileData $file, string $actorId): bool;

    public function canPublish(FileData $file, string $actorId): bool;
}
