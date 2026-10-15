<?php

declare(strict_types=1);

namespace Tutoring\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Tutoring\Application\Ports\Content\LibraryReader;

/** C3.2: learning is skeleton_not_implemented; no use case calls content yet. Every call throws before any SQL/IO. */
final class ContentLibraryReader implements LibraryReader
{
    public function materialExists(string $materialId): bool
    {
        throw new CapabilityUnavailable('learning.content.library_reader.material_exists', 'content', 'skeleton_not_implemented');
    }
}
