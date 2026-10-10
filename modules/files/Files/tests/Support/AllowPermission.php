<?php

declare(strict_types=1);

namespace Files\Tests\Support;

use Files\Application\Permissions\ObjectPermission;

final class AllowPermission implements ObjectPermission
{
    public bool $allow = true;

    public function allows(string $ownerService, string $objectType, string $objectId, ?string $principal, string $purpose, ?int $expectedRevision): bool
    {
        return $this->allow && $principal !== null && $principal !== '';
    }
}
