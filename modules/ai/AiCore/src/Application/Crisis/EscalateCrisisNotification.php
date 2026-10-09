<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class EscalateCrisisNotification
{
    public function __construct(
        private CrisisSlaMetrics|false|null $sla = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $eventId): bool
    {
        $schoolId = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId() ?? throw new \LogicException('Эскалация кризиса требует школьного контекста.');
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.crisis.escalatecrisisnotification.execute');
        $event = AiCrisisEvent::query()->whereKey($eventId)->firstOrFail();
        $breached = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->sla, \AiCore\Infrastructure\Crisis\CrisisSlaMetrics::class)->isBreached(event: $event, schoolId: $schoolId);
        if ($breached) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->sla, \AiCore\Infrastructure\Crisis\CrisisSlaMetrics::class)->alertIfBreached(event: $event, schoolId: $schoolId);
        }

        return $breached;
    }
}
