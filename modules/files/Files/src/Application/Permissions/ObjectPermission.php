<?php

declare(strict_types=1);

namespace Files\Application\Permissions;

interface ObjectPermission
{
    public function allows(string $ownerService, string $objectType, string $objectId, ?string $accountId, ?string $scopeId, string $purpose, ?int $expectedRevision): bool;
}
