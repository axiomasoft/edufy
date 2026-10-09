<?php

declare(strict_types=1);

namespace Files\Contracts;

interface AttachmentArchivePolicy
{
    public function isArchived(string $attachableId): bool;
}
