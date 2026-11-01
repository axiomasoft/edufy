<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Files;

interface FileReferenceVisibility
{
    /** @param list<string> $fileIds
     * @return array<string, bool> Every missing or unclear grant denies. */
    public function visible(string $accountId, array $fileIds): array;
}
