<?php

declare(strict_types=1);

namespace Tutoring\Application\Ports\Content;

/** C3.2: consumer port of owner content (Library material for a course step). No contract operation yet: unavailable adapter. */
interface LibraryReader
{
    public function materialExists(string $materialId): bool;
}
