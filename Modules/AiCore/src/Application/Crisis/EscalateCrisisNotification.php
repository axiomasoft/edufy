<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use Platform\Contracts\TenantContext;

final readonly class EscalateCrisisNotification
{
    public function __construct(
        private CrisisSlaMetrics $sla,
        private TenantContext $tenant,
    ) {}

    public function execute(string $eventId): bool
    {
        $schoolId = $this->tenant->schoolId() ?? throw new \LogicException('Эскалация кризиса требует школьного контекста.');
        $event = AiCrisisEvent::query()->whereKey($eventId)->firstOrFail();
        $breached = $this->sla->isBreached(event: $event, schoolId: $schoolId);
        if ($breached) {
            $this->sla->alertIfBreached(event: $event, schoolId: $schoolId);
        }

        return $breached;
    }
}
