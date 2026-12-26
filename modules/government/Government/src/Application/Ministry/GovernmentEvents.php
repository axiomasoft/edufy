<?php

declare(strict_types=1);

namespace Government\Application\Ministry;

use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Domain\Ministry\Events\SchoolJurisdictionChanged;

final readonly class GovernmentEvents
{
    public function __construct(
        private EventBus|\Closure|null $events = null,
        private EventRegistry|\Closure|null $registry = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {}

    public function schoolJurisdictionChanged(
        string $schoolId,
        string $ministryId,
        string $historyId,
        string $actorId,
        int $revision,
        string $validFrom,
    ): void {
        RuntimeOwnerAdmission::requireFor('government.jurisdiction.change', null);
        RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new SchoolJurisdictionChanged(
            tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
            registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
            payload: [
                'school_id' => $schoolId,
                'ministry_id' => $ministryId,
                'history_id' => $historyId,
                'revision' => $revision,
                'valid_from' => $validFrom,
            ],
            actor: ['type' => 'user', 'id' => $actorId],
        ));
    }
}
