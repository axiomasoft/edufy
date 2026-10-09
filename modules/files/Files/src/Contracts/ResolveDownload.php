<?php

declare(strict_types=1);

namespace Files\Contracts;

interface ResolveDownload
{
    public function resolve(string $fileId, string $actorId): ?FileData;
}
