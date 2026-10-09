<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/ResolveDownload (owner: files); disposition pending:B3.1 (A2.5). */
interface ResolveDownload
{
    public function resolve(string $fileId, string $actorId): ?FileData;
}
