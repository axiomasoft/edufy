<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Lifecycle;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Carbon\CarbonImmutable;
use Notifications\Domain\Models\Notification;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;
use Notifications\Application\Ports\Platform\RetentionDays;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class NotificationRetentionPolicy implements RetentionPolicy
{
    public function __construct(
        private PartitionRetentionPort|false|null $partitions = null,
        private RetentionDays|false|null $retention = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function model(): string
    {
        return Notification::class;
    }

    public function mechanism(): string
    {
        return 'detach-drop';
    }

    public function settingKey(): string
    {
        return 'ntf.retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention', 'crisis_retention_floor'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        NotificationsAdmission::require('notifications.lifecycle.purge');
        return NotificationsAdmission::resolve($this->partitions, \Notifications\Application\Ports\Platform\PartitionRetentionPort::class)->purge(parent: (new Notification)->getTable(), at: $at, guard: function (string $partition, CarbonImmutable $upper, CarbonImmutable $at): ?string {
            // Empty partitions still need an expired platform bound.
            if ($upper > $at->subDays(NotificationsAdmission::resolve($this->retention, \Notifications\Application\Ports\Platform\RetentionDays::class)->days(key: $this->settingKey()))) {
                return 'retention';
            }
            foreach (NotificationsAdmission::resolve($this->partitions, \Notifications\Application\Ports\Platform\PartitionRetentionPort::class)->groups(partition: $partition) as $row) {
                $check = function () use ($row, $at, $upper): ?string {
                    $days = NotificationsAdmission::resolve($this->retention, \Notifications\Application\Ports\Platform\RetentionDays::class)->days(key: $this->settingKey());
                    if ($upper > $at->subDays($days) || CarbonImmutable::parse($row->newest) >= $at->subDays($days)) {
                        return 'retention';
                    }
                    $years = NotificationsAdmission::resolve($this->retention, \Notifications\Application\Ports\Platform\RetentionDays::class)->days(key: 'privacy.crisis_event_retention_years');
                    if ($row->category === 'crisis' && ($upper > $at->subYears($years) || CarbonImmutable::parse($row->newest) >= $at->subYears($years))) {
                        return 'crisis_retention_floor';
                    }

                    return null;
                };
                /** @var string|null $reason */
                $reason = $row->school_id === null ? $check() : NotificationsAdmission::resolve($this->tenant, \Edufy\Kernel\Tenancy\TenantContext::class)->runForSchool(schoolId: $row->school_id, operation: $check);
                if ($reason !== null) {
                    return $reason;
                }
            }

            return null;
        });
    }
}
