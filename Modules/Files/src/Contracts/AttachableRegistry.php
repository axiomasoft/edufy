<?php

declare(strict_types=1);

namespace Files\Contracts;

use Closure;

interface AttachableRegistry
{
    /**
     * @param  AttachableVisibility|Closure(): AttachableVisibility  $visibility
     * @param  Closure(): array<int, NamedFileReference>|null  $namedFileReferences
     */
    public function register(string $attachableType, AttachableVisibility|Closure $visibility, ?AttachmentArchivePolicy $archivePolicy = null, ?Closure $namedFileReferences = null): void;

    public function has(string $attachableType): bool;

    public function visibilityFor(string $attachableType): AttachableVisibility;

    public function isArchived(string $attachableType, string $attachableId): bool;

    /** @return list<NamedFileReference> */
    public function namedFileReferences(): array;
}
