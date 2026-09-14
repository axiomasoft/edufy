<?php

declare(strict_types=1);

namespace Files\Contracts;

interface HasAttachment
{
    public function hasAttachment(string $attachableType, string $attachableId): bool;
}
