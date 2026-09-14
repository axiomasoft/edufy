<?php

declare(strict_types=1);

namespace Files\Contracts;

use Files\Domain\Models\File;

interface AttachableVisibility
{
    public function canView(File $file, string $actorId): bool;

    public function canPublish(File $file, string $actorId): bool;
}
