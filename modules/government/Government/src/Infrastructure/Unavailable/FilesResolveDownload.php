<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Files\FileData;
use Government\Application\Ports\Files\ResolveDownload;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class FilesResolveDownload implements ResolveDownload
{
    public function resolve(string $fileId, string $actorId): ?FileData
    {
        throw new CapabilityUnavailable('government.files.resolve_download.resolve', 'files', 'pending:government.files.resolve_download.resolve');
    }
}
