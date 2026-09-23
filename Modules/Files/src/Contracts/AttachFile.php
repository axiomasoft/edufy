<?php

declare(strict_types=1);

namespace Files\Contracts;

interface AttachFile
{
    public function attach(string $fileId, string $attachableType, string $attachableId): FileData;
}
