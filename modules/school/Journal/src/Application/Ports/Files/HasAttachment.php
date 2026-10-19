<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/HasAttachment (owner: files); owning Files protocol pending. */
interface HasAttachment
{
    public function hasAttachment(string $attachableType, string $attachableId): bool;
}
