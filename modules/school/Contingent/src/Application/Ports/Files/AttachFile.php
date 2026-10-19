<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachFile (owner: files); owning Files protocol pending. */
interface AttachFile
{
    public function attach(string $fileId, string $attachableType, string $attachableId): FileData;
}
