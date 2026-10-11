<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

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

        return app(NotificationPartitionMaintenance::class)->purge(at: $at);
    }
}
