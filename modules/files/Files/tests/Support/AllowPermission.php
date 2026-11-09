<?php

declare(strict_types=1);

namespace Files\Tests\Support;

use Files\Application\Permissions\ObjectPermission;

final class AllowPermission implements ObjectPermission
{
    public bool $allow = true;

    public function allows(string $ownerService, string $objectType, string $objectId, ?string $accountId, ?string $scopeId, string $purpose, ?int $expectedRevision): bool
    {
        return $this->allow && $accountId !== null && $accountId !== '';
    }
}
