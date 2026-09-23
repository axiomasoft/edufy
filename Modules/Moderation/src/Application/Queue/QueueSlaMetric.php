<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Moderation\Contracts\ModerationQueue;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\ModelSnapshot;

final readonly class QueueSlaMetric
{
    public function __construct(private SettingsPort $settings, private ModerationQueue $queue) {}

    /** @return array{sla_hours: int, overdue_count: int, overdue_ids: list<string>} */
    public function snapshot(?string $schoolId = null): array
    {
        $slaHours = ModelSnapshot::intFromScalar($this->settings->resolve(
            key: 'mod.held_queue_sla_hours',
            scopeIds: $schoolId === null ? [] : ['school' => $schoolId],
        ));
        $overdue = $this->queue->overdueHeldIds(slaHours: $slaHours);

        return ['sla_hours' => $slaHours, 'overdue_count' => count($overdue), 'overdue_ids' => $overdue];
    }
}
