<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\Identity\SchoolPermissionReader;
use SchoolOrg\Contracts\SchoolPermissionReader as OwnerReader;

final readonly class LocalSchoolPermissionReader implements SchoolPermissionReader
{
    public function __construct(private OwnerReader $reader) {}

    public function roleFor(string $actorId, string $permission): ?string
    {
        return $this->reader->roleFor(actorId: $actorId, permission: $permission);
    }

    public function actorIdsFor(string $permission): array
    {
        return $this->reader->actorIdsFor(permission: $permission);
    }
}
