<?php

declare(strict_types=1);

namespace Government\Application\Ministry;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ports\Identity\MinistryAuthorization;
use LogicException;

final readonly class MinistryContextRunner
{
    public function __construct(
        private MinistryAuthorization|\Closure|null $authorization = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {
        RuntimeOwnerAdmission::requireFor('government.identity.ministry_context', null);
    }

    public function runForMinistry(string $userId, string $ministryId, callable $operation): mixed
    {
        RuntimeOwnerAdmission::requireFor('government.identity.ministry_context', null);
        $execute = function () use ($userId, $ministryId, $operation): mixed {
            return RuntimeOwnerAdmission::resolveCollaborator($this->authorization, MinistryAuthorization::class)
                ->withinContext(userId: $userId, panelId: 'gov', type: 'ministry', id: $ministryId, operation: $operation);
        };

        if ($this->tenant()->isPlatform() || $this->hasSchoolTenant()) {
            return $execute();
        }

        return $this->tenant()->runFor(TenantKey::platform(), $execute);
    }

    private function hasSchoolTenant(): bool
    {
        try {
            return $this->tenant()->key()->storedId() !== null;
        } catch (LogicException) {
            return false;
        }
    }

    private function tenant(): TenantContext
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class);
    }
}
