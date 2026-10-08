<?php

declare(strict_types=1);

namespace Identity\Application\Authorization;

use AzGuard\Context\AuthorizationContext;
use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionResolverInterface;
use Identity\Contracts\SchoolContextResolver;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;
use Platform\Contracts\TenantContext;

final readonly class ExplicitSchoolContextResolver implements SchoolContextResolver
{
    public function __construct(private SchoolMembershipReader $memberships, private TenantContext $tenant, private AuthorizationContextManager $contexts, private PermissionResolverInterface $permissions) {}

    public function availableSchools(string $userId): array
    {
        if (User::query()->whereKey($userId)->whereNotNull('merged_into_id')->exists()) {
            return [];
        }

        return $this->memberships->schoolIds(userId: $userId);
    }

    public function resolve(string $userId, ?string $explicitSchoolId): string
    {
        if ($explicitSchoolId === null) {
            throw new SchoolContextException('school-context-required');
        }
        if (! in_array($explicitSchoolId, $this->availableSchools($userId), true)) {
            throw new SchoolContextException('school-membership-required');
        }

        return $explicitSchoolId;
    }

    public function runForSchool(string $userId, string $schoolId, callable $operation): mixed
    {
        $schoolId = $this->resolve(userId: $userId, explicitSchoolId: $schoolId);
        $user = User::query()->findOrFail($userId);
        $previous = $this->contexts->current('app');
        $this->permissions->forgetForUser(user: $user, panelId: 'app');
        $this->contexts->set(new AuthorizationContext(panelId: 'app', contextType: 'school', contextId: $schoolId));
        try {
            return $this->tenant->runForSchool(schoolId: $schoolId, operation: $operation);
        } finally {
            $previous === null ? $this->contexts->clear('app') : $this->contexts->set($previous);
            $this->permissions->forgetForUser(user: $user, panelId: 'app');
        }
    }
}
