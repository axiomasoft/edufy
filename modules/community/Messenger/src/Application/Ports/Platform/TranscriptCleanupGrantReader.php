<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Platform;

interface TranscriptCleanupGrantReader
{
    /** Current owner-issued execution decision metadata; never a content/key/backup grant.
     * @return array<string,mixed> */
    public function current(string $grant, string $token, string $jobHash): array;
}
