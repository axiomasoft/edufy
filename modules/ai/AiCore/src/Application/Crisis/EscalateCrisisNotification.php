<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class EscalateCrisisNotification
{
    public function __construct(
        private CrisisSlaMetrics|false|null $sla = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $eventId): bool
    {
        $schoolId = RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId() ?? throw new \LogicException('Эскалация кризиса требует школьного контекста.');
        RuntimeOwnerAdmission::requireFor('ai.application.crisis.escalatecrisisnotification.execute', 'ai');
        $event = AiCrisisEvent::query()->whereKey($eventId)->firstOrFail();
        $breached = RuntimeOwnerAdmission::resolveCollaborator($this->sla, CrisisSlaMetrics::class)->isBreached(event: $event, schoolId: $schoolId);
        if ($breached) {
            RuntimeOwnerAdmission::resolveCollaborator($this->sla, CrisisSlaMetrics::class)->alertIfBreached(event: $event, schoolId: $schoolId);
        }

        return $breached;
    }
}
