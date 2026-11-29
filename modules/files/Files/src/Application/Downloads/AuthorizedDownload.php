<?php

declare(strict_types=1);

namespace Files\Application\Downloads;

final readonly class AuthorizedDownload
{
    public function __construct(
        public string $fileId,
        public string $storageKey,
        public string $mime,
        public int $sizeBytes,
        public ?string $sha256,
        public ?string $localAccelPath,
    ) {}
}
