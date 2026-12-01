<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Files;

interface SchoolCrmVaultPort
{
    public function allowsCrm(string $schoolId, string $actorId): bool;

    public function ensureProcessFolder(string $schoolId, string $processId, string $operationId, string $actorId): string;

    /** @return array<string, mixed>|null Files' receipt after checking the binding and file ACL. */
    public function authorizeAttachment(string $schoolId, string $fileId, string $actorId): ?array;
}
