<?php

declare(strict_types=1);

namespace Identity\Application\Authorization;

use Closure;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Identity\Contracts\SchoolPermissionReader;

final readonly class AuditedContingentRead
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private AuditPort|Closure|null $audit = null,
        private SchoolPermissionReader|Closure|null $permissions = null,
    ) {}

    public function execute(string $actorId, string $permission, string $objectType, string $objectId, callable $read): mixed
    {
        ServiceCatalog::requireCapability('identity.audited_school_read');

        $school = $this->tenant()->schoolId();
        $role = $this->permissions()->roleFor(actorId: $actorId, permission: $permission);
        if ($school === null || $role === null) {
            throw new SchoolContextException('sensitive-access-denied');
        }

        return $this->audit()->sensitiveRead(record: new AuditRecord(action: $permission, actorId: $actorId, actorRole: $role, panel: 'app', schoolId: $school, accessKind: 'read', objectType: $objectType, objectId: $objectId), read: $read);
    }

    private function tenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function audit(): AuditPort
    {
        $dependency = $this->audit;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuditPort::class));
    }

    private function permissions(): SchoolPermissionReader
    {
        $dependency = $this->permissions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(SchoolPermissionReader::class));
    }
}
