<?php

declare(strict_types=1);

namespace Journal\Contracts;

use Journal\Domain\Models\Assignment;

interface AssignmentWriter
{
    /** @param array<string, mixed> $attributes */
    public function issue(array $attributes, string $actorId): Assignment;
}
