<?php

declare(strict_types=1);

namespace Files\Contracts;

use Files\Domain\Models\File;

interface ResolveDownload
{
    public function resolve(string $fileId, string $actorId): ?File;
}
