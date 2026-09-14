<?php

declare(strict_types=1);

namespace Notifications\Application;

use Contingent\Contracts\TransferNotifier;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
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

final readonly class NotifyAction implements NotificationBus, TransferNotifier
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

    /**
     * @param  list<string>  $userIds
     * @param  array<string, string>  $payload
     */
    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void
    {
        $this->tenant->assertSchool($schoolId);
        foreach (User::query()->whereIn(column: 'id', values: array_values(array_unique($userIds)))->cursor() as $user) {
            // This system-owned audience includes former school members and external initiators.
            $dailyDigest = $this->tenant->runPlatform(operation: fn (): bool => $this->settings->resolve(key: 'ntf.digest_mode', scopeIds: ['user' => (string) $user->id]) === 'daily_digest') === true;
            $this->saveNotification(user: $user, category: NotificationCategory::Enrollment, payload: $payload, schoolId: $schoolId, deferDelivery: true, dailyDigest: $dailyDigest);
        }
    }

    public function notify(User $user, NotificationCategory $category, array $payload, ?string $schoolId = null): Notification
    {
        return $this->saveNotification(user: $user, category: $category, payload: $payload, schoolId: $schoolId, deferDelivery: false);
    }

    /** @param array<string, mixed> $payload */
    private function saveNotification(User $user, NotificationCategory $category, array $payload, ?string $schoolId, bool $deferDelivery, ?bool $dailyDigest = null): Notification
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

        $dailyDigest ??= $this->settings->resolve(
            key: 'ntf.digest_mode',
            scopeIds: ['user' => (string) $user->id],
        ) === 'daily_digest';

        foreach ($this->preferences->resolve(user: $user, category: $category) as $channel) {
            if (! $this->allowlist->allows(category: $category, channel: $channel, schoolId: $resolvedSchoolId)) {
                $this->auditRejectedChannel(notification: $notification, channel: $channel, schoolId: $resolvedSchoolId, category: $category);

                continue;
            }

            if ($category !== NotificationCategory::Crisis && $dailyDigest) {
                continue;
            }

            $driver = $this->drivers[$channel->value] ?? new UnconfiguredChannelDriver(channel: $channel);
            if ($deferDelivery) {
                // Fail an explicit configuration gate before committing the domain transition.
                if ($driver instanceof UnconfiguredChannelDriver) {
                    $driver->deliver(user: $user, notification: $notification);
                }
                DB::afterCommit(fn () => $driver->deliver(user: $user, notification: $notification));
            } else {
                $driver->deliver(user: $user, notification: $notification);
            }
        }

        return $notification;
    }

    private function auditRejectedChannel(Notification $notification, NotificationChannel $channel, ?string $schoolId, NotificationCategory $category): void
    {
        $this->audit->write(record: new AuditRecord(
            action: 'notifications.channel_rejected',
            schoolId: $schoolId,
            objectType: Notification::class,
            objectId: $notification->id,
            payload: ['category' => $category->value, 'channel' => $channel->value],
        ));
    }
}
