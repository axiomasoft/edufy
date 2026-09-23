<?php

declare(strict_types=1);

namespace Files\Contracts;

interface ReplaceAttachments
{
    /** @param list<string> $fileIds */
    public function replace(string $attachableType, string $attachableId, array $fileIds): void;
}
