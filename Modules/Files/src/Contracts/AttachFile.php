<?php

declare(strict_types=1);

namespace Files\Contracts;

use Files\Domain\Models\File;

interface AttachFile
{
    public function attach(string $fileId, string $attachableType, string $attachableId): File;
}
