<?php

declare(strict_types=1);

namespace Government\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Government\Application\Ports\Files\FileData;
use Government\Application\Ports\Files\ResolveDownload;

/** A2.5: files capability is not available in the government service until pending:B3.1; every call throws before any SQL/IO. */
final class FilesResolveDownload implements ResolveDownload
{
    public function resolve(string $fileId, string $actorId): ?FileData
    {
        throw new CapabilityUnavailable('government.files.resolve_download.resolve', 'files', 'pending:government.files.resolve_download.resolve');
    }
}
