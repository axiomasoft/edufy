<?php

declare(strict_types=1);

namespace Files\Contracts;

use Files\Domain\Models\File;

interface PublishFile
{
    public function publish(string $fileId, string $actorId): File;
}
