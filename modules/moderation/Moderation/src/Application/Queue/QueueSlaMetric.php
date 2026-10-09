<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Moderation\Contracts\ModerationQueue;
use Moderation\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class QueueSlaMetric
{
    public function __construct(private SettingsPort|false|null $settings = null, private ModerationQueue|false|null $queue = null) {}

    /** @return array{sla_hours: int, overdue_count: int, overdue_ids: list<string>} */
    public function snapshot(?string $schoolId = null): array
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.queue.queueslametric.snapshot');
        $slaHours = ModelSnapshot::intFromScalar(\Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Moderation\Application\Ports\Platform\SettingsPort::class)->resolve(
            key: 'mod.held_queue_sla_hours',
            scopeIds: $schoolId === null ? [] : ['school' => $schoolId],
        ));
        $overdue = \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->queue, \Moderation\Contracts\ModerationQueue::class)->overdueHeldIds(slaHours: $slaHours);

        return ['sla_hours' => $slaHours, 'overdue_count' => count($overdue), 'overdue_ids' => $overdue];
    }
}
