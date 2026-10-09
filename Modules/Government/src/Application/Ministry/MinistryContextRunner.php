<?php

declare(strict_types=1);

namespace Government\Application\Ministry;

use Government\Infrastructure\Composition\GovernmentAdmission;

use AzGuard\Context\AuthorizationContext;
use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionResolverInterface;
use Identity\Domain\Models\User;
use LogicException;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MinistryContextRunner
{
    public function __construct(
        private AuthorizationContextManager|\Closure|null $contexts = null,
        private PermissionResolverInterface|\Closure|null $permissions = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {
        GovernmentAdmission::require('government.identity.ministry_context');
    }

    public function runForMinistry(string $userId, string $ministryId, callable $operation): mixed
    {
        GovernmentAdmission::require('government.identity.ministry_context');
        $execute = function () use ($userId, $ministryId, $operation): mixed {
            $user = User::query()->findOrFail($userId);
            $previous = $this->contexts->current(panelId: 'gov');
            $this->permissions->forgetForUser(user: $user, panelId: 'gov');
            $this->contexts->set(new AuthorizationContext(
                panelId: 'gov',
                contextType: 'ministry',
                contextId: $ministryId,
            ));

            try {
                return $operation();
            } finally {
                $previous === null ? $this->contexts->clear(panelId: 'gov') : $this->contexts->set($previous);
                $this->permissions->forgetForUser(user: $user, panelId: 'gov');
            }
        };

        if ($this->tenant->isPlatform() || $this->hasSchoolTenant()) {
            return $execute();
        }

        return $this->tenant->runPlatform($execute);
    }

    private function hasSchoolTenant(): bool
    {
        try {
            return $this->tenant->schoolId() !== null;
        } catch (LogicException) {
            return false;
        }
    }
}
