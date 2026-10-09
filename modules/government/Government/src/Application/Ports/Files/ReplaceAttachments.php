<?php

declare(strict_types=1);

namespace Government\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/ReplaceAttachments (owner: files); disposition pending:B3.1 (A2.5). */
interface ReplaceAttachments
{
    /** @param list<string> $fileIds */
    public function replace(string $attachableType, string $attachableId, array $fileIds): void;
}
