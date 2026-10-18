<?php

declare(strict_types=1);

namespace Tutoring\Application\Ports\Content;

/** Consumer port of owner content (Library material for a course step). No contract operation yet: unavailable adapter. */
interface LibraryReader
{
    public function materialExists(string $materialId): bool;
}
