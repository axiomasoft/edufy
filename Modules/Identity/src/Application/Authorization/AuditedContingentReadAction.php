<?php

declare(strict_types=1);

namespace Identity\Application\Authorization;

use AzGuard\Contracts\PermissionResolverInterface;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\MembershipRoleSource;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\TenantContext;

final readonly class AuditedContingentReadAction
{
    public function __construct(private TenantContext $tenant, private AuditPort $audit, private MembershipRoleSource $roles, private PermissionResolverInterface $permissions) {}

    public function execute(string $actorId, string $permission, string $objectType, string $objectId, callable $read): mixed
    {
        $school = $this->tenant->schoolId();
        $user = User::query()->findOrFail($actorId);
        $roles = $this->roles->roles($actorId);
        if ($school === null || $roles === [] || ! str_starts_with($permission, 'app.') || ! $this->permissions->forUser(user: $user, panelId: 'app')->grants($permission)) {
            throw new SchoolContextException('sensitive-access-denied');
        }

        return $this->audit->sensitiveRead(record: new AuditRecord(action: $permission, actorId: $actorId, actorRole: (new $roles[0])->getName(), panel: 'app', schoolId: $school, accessKind: 'read', objectType: $objectType, objectId: $objectId), read: $read);
    }
}
