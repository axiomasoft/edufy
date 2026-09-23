<?php

declare(strict_types=1);

namespace Government\Application\Ministry;

use Government\Domain\Ministry\Events\SchoolJurisdictionChanged;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\TenantContext;

final readonly class GovernmentEvents
{
    public function __construct(
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    public function schoolJurisdictionChanged(
        string $schoolId,
        string $ministryId,
        string $historyId,
        string $actorId,
    ): void {
        $this->events->publish(new SchoolJurisdictionChanged(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: [
                'school_id' => $schoolId,
                'ministry_id' => $ministryId,
                'history_id' => $historyId,
            ],
            actor: ['type' => 'user', 'id' => $actorId],
        ));
    }
}
