<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachmentArchivePolicy (owner: files); disposition pending:B3.1 (A2.5). */
interface AttachmentArchivePolicy
{
    public function isArchived(string $attachableId): bool;
}
