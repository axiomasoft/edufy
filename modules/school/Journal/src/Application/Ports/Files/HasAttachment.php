<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/HasAttachment (owner: files); disposition pending:B3.1 (A2.5). */
interface HasAttachment
{
    public function hasAttachment(string $attachableType, string $attachableId): bool;
}
