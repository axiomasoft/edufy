<?php

declare(strict_types=1);

namespace Notifications\Application;

use Identity\Domain\Models\User;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Channels\UnconfiguredChannelDriver;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

final readonly class NotifyAction implements NotificationBus
{
    /** @param array<string, ChannelDriver> $drivers */
    public function __construct(
        private PreferenceResolver $preferences,
        private ChannelAllowlist $allowlist,
        private SettingsPort $settings,
        private TenantContext $tenant,
        private AuditPort $audit,
        private array $drivers,
    ) {}

    public function notify(User $user, NotificationCategory $category, array $payload, ?string $schoolId = null): Notification
    {
        $resolvedSchoolId = $schoolId ?? $this->tenant->schoolId();
        $this->tenant->assertSchool($resolvedSchoolId);

        $notification = Notification::query()->create(attributes: [
            'type' => $category->value,
            'notifiable_type' => $user::class,
            'notifiable_id' => $user->id,
            'data' => $payload,
            'category' => $category,
            'school_id' => $resolvedSchoolId,
            'delivered_in_digest' => false,
        ]);

        $dailyDigest = $this->settings->resolve(
            key: 'ntf.digest_mode',
            scopeIds: ['user' => $user->id],
        ) === 'daily_digest';

        foreach ($this->preferences->resolve(user: $user, category: $category) as $channel) {
            if (! $this->allowlist->allows(category: $category, channel: $channel, schoolId: $resolvedSchoolId)) {
                $this->auditRejectedChannel(notification: $notification, channel: $channel, schoolId: $resolvedSchoolId);

                continue;
            }

            if ($category !== NotificationCategory::Crisis && $dailyDigest) {
                continue;
            }

            ($this->drivers[$channel->value] ?? new UnconfiguredChannelDriver(channel: $channel))
                ->deliver(user: $user, notification: $notification);
        }

        return $notification;
    }

    private function auditRejectedChannel(Notification $notification, NotificationChannel $channel, ?string $schoolId): void
    {
        $this->audit->write(record: new AuditRecord(
            action: 'notifications.channel_rejected',
            schoolId: $schoolId,
            objectType: Notification::class,
            objectId: $notification->id,
            payload: ['category' => $notification->category->value, 'channel' => $channel->value],
        ));
    }
}
