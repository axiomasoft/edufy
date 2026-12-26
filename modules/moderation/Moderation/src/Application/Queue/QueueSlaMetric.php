<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Moderation\Application\Ports\Platform\SettingsPort;
use Moderation\Contracts\ModerationQueue;

final readonly class QueueSlaMetric
{
    public function __construct(private SettingsPort|false|null $settings = null, private ModerationQueue|false|null $queue = null) {}

    /** @return array{sla_hours: int, overdue_count: int, overdue_ids: list<string>} */
    public function snapshot(?string $schoolId = null): array
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.queue.queueslametric.snapshot', 'moderation');
        $slaHours = ModelSnapshot::intFromScalar(RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(
            key: 'mod.held_queue_sla_hours',
            scopeIds: $schoolId === null ? [] : ['school' => $schoolId],
        ));
        $overdue = RuntimeOwnerAdmission::resolveCollaborator($this->queue, ModerationQueue::class)->overdueHeldIds(slaHours: $slaHours);

        return ['sla_hours' => $slaHours, 'overdue_count' => count($overdue), 'overdue_ids' => $overdue];
    }
}
