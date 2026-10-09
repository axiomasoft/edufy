<?php

declare(strict_types=1);

namespace Identity\Application\Authorization;

use App\Runtime\CompositionManifest;
use Closure;
use AzGuard\Context\AuthorizationContext;
use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionResolverInterface;
use Identity\Contracts\SchoolContextResolver;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ExplicitSchoolContextResolver implements SchoolContextResolver
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private SchoolMembershipReader|Closure|null $memberships = null,
        private TenantContext|Closure|null $tenant = null,
        private AuthorizationContextManager|Closure|null $contexts = null,
        private PermissionResolverInterface|Closure|null $permissions = null,
    ) {}

    public function availableSchools(string $userId): array
    {
        app(CompositionManifest::class)->requireCapability('identity.school_context');

        if (User::query()->whereKey($userId)->whereNotNull('merged_into_id')->exists()) {
            return [];
        }

        return $this->memberships()->schoolIds(userId: $userId);
    }

    public function resolve(string $userId, ?string $explicitSchoolId): string
    {
        app(CompositionManifest::class)->requireCapability('identity.school_context');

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
        app(CompositionManifest::class)->requireCapability('identity.school_context');

        $schoolId = $this->resolve(userId: $userId, explicitSchoolId: $schoolId);
        $user = User::query()->findOrFail($userId);
        $previous = $this->contexts()->current('app');
        $this->permissions()->forgetForUser(user: $user, panelId: 'app');
        $this->contexts()->set(new AuthorizationContext(panelId: 'app', contextType: 'school', contextId: $schoolId));
        try {
            return $this->tenant()->runForSchool(schoolId: $schoolId, operation: $operation);
        } finally {
            $previous === null ? $this->contexts()->clear('app') : $this->contexts()->set($previous);
            $this->permissions()->forgetForUser(user: $user, panelId: 'app');
        }
    }
    private function memberships(): SchoolMembershipReader
    {
        $dependency = $this->memberships;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(SchoolMembershipReader::class));
    }

    private function tenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function contexts(): AuthorizationContextManager
    {
        $dependency = $this->contexts;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuthorizationContextManager::class));
    }

    private function permissions(): PermissionResolverInterface
    {
        $dependency = $this->permissions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(PermissionResolverInterface::class));
    }
}
