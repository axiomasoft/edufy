<?php

declare(strict_types=1);

namespace Files\Tests\Support;

use Files\Contracts\AttachmentArchivePolicy;

/** Named Files-local archive fact fixture; it does not supply a foreign object's missing archive protocol. */
final readonly class CommandArchivePolicy implements AttachmentArchivePolicy
{
    public function __construct(private bool $archived) {}

    public function isArchived(string $attachableId): bool
    {
        return $this->archived;
    }
}
