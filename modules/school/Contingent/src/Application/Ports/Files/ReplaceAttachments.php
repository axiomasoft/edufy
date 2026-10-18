<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/ReplaceAttachments (owner: files); owning Files protocol pending. */
interface ReplaceAttachments
{
    /** @param list<string> $fileIds */
    public function replace(string $attachableType, string $attachableId, array $fileIds): void;
}
