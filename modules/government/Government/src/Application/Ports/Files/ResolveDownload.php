<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/ResolveDownload (owner: files); calls stay within the files owner boundary. */
interface ResolveDownload
{
    public function resolve(string $fileId, string $actorId): ?FileData;
}
