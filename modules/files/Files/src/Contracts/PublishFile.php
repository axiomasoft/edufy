<?php

declare(strict_types=1);

namespace Files\Contracts;

interface PublishFile
{
    public function publish(string $fileId, string $actorId): FileData;
}
