<?php

declare(strict_types=1);

namespace Identity\Application\Authorization;

use Identity\Contracts\SchoolPermissionReader;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\TenantContext;

final readonly class AuditedContingentReadAction
{
    public function __construct(private TenantContext $tenant, private AuditPort $audit, private SchoolPermissionReader $permissions) {}

    public function execute(string $actorId, string $permission, string $objectType, string $objectId, callable $read): mixed
    {
        $school = $this->tenant->schoolId();
        $role = $this->permissions->roleFor(actorId: $actorId, permission: $permission);
        if ($school === null || $role === null) {
            throw new SchoolContextException('sensitive-access-denied');
        }

        return $this->audit->sensitiveRead(record: new AuditRecord(action: $permission, actorId: $actorId, actorRole: $role, panel: 'app', schoolId: $school, accessKind: 'read', objectType: $objectType, objectId: $objectId), read: $read);
    }
}
