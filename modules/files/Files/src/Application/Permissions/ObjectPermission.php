<?php

declare(strict_types=1);

namespace Files\Application\Permissions;

interface ObjectPermission
{
    public function allows(string $ownerService, string $objectType, string $objectId, ?string $principal, string $purpose, ?int $expectedRevision): bool;
}
