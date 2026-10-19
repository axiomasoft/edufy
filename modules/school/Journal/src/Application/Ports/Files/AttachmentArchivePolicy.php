<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachmentArchivePolicy (owner: files); owning Files protocol pending. */
interface AttachmentArchivePolicy
{
    public function isArchived(string $attachableId): bool;
}
