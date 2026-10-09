<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/AttachFile (owner: files); disposition pending:B3.1 (A2.5). */
interface AttachFile
{
    public function attach(string $fileId, string $attachableType, string $attachableId): FileData;
}
