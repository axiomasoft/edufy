<?php

declare(strict_types=1);

namespace Files\Contracts;

use Closure;

interface AttachableRegistry
{
    /** @param AttachableVisibility|Closure(): AttachableVisibility $visibility */
    public function register(string $attachableType, AttachableVisibility|Closure $visibility, ?AttachmentArchivePolicy $archivePolicy = null): void;

    public function has(string $attachableType): bool;

    public function visibilityFor(string $attachableType): AttachableVisibility;

    public function isArchived(string $attachableType, string $attachableId): bool;
}
