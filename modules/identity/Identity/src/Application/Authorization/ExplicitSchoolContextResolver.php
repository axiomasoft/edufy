<?php

declare(strict_types=1);

namespace Identity\Application\Authorization;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Contracts\SchoolContextResolver;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;

final readonly class ExplicitSchoolContextResolver implements SchoolContextResolver
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private SchoolMembershipReader|Closure|null $memberships = null,
        private TenantContext|Closure|null $tenant = null,
        private AuthorizationEngine|Closure|null $authorization = null,
    ) {}

    public function availableSchools(string $userId): array
    {
        ServiceCatalog::requireCapability('identity.school_context');

        if (User::query()->whereKey($userId)->whereNotNull('merged_into_id')->exists()) {
            return [];
        }

        return $this->memberships()->schoolIds(userId: $userId);
    }

    public function resolve(string $userId, ?string $explicitSchoolId): string
    {
        ServiceCatalog::requireCapability('identity.school_context');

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
        ServiceCatalog::requireCapability('identity.school_context');

        $schoolId = $this->resolve(userId: $userId, explicitSchoolId: $schoolId);
        $user = User::query()->findOrFail($userId);

        return $this->authorization()->withinContext(
            user: $user,
            panelId: 'app',
            type: 'school',
            id: $schoolId,
            operation: fn (): mixed => $this->tenant()->runForSchool(schoolId: $schoolId, operation: $operation),
        );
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

    private function authorization(): AuthorizationEngine
    {
        $dependency = $this->authorization;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuthorizationEngine::class));
    }
}
