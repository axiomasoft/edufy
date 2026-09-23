<?php

declare(strict_types=1);

namespace Notifications\Application;

use Contingent\Contracts\TransferNotifier;
use DateTimeImmutable;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Contracts\ParentVisibility;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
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
        private ParentVisibility $visibility,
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

    public function enqueueDigest(string $recipientId, ?string $schoolId, string $notificationId, DateTimeImmutable $notificationCreatedAt, DateTimeImmutable $windowStartsAt, DateTimeImmutable $windowEndsAt, array $channels): int
    {
        $this->tenant->assertSchool($schoolId);

        $created = 0;
        foreach ($channels as $channel) {
            $intent = NotificationDeliveryIntent::query()->firstOrCreate([
                'recipient_id' => $recipientId,
                'school_key' => $schoolId ?? 'platform',
                'window_starts_at' => $windowStartsAt,
                'window_ends_at' => $windowEndsAt,
                'channel' => $channel->value,
            ], [
                'notification_id' => $notificationId,
                'notification_created_at' => $notificationCreatedAt,
                'school_id' => $schoolId,
                'due_at' => $windowEndsAt,
            ]);
            $created += $intent->wasRecentlyCreated ? 1 : 0;
        }

        return $created;
    }

    public function sweepDigestIntents(int $limit = 100): int
    {
        $limit = min(max($limit, 1), 1000);
        $token = (string) Str::uuid7();
        $intents = DB::transaction(function () use ($limit, $token): array {
            $rows = NotificationDeliveryIntent::query()->where('status', 'pending')->where('due_at', '<=', now())
                ->orderBy('due_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->get();
            foreach ($rows as $intent) {
                $intent->update(['status' => 'delivering', 'claim_token' => $token, 'claimed_at' => now(), 'updated_at' => now()]);
            }

            return $rows->all();
        });

        foreach ($intents as $intent) {
            try {
                /** @var User|null $user */
                $user = User::withTrashed()->whereKey($intent->recipient_id)->first();
                $notification = Notification::query()->where('id', $intent->notification_id)->where('created_at', $intent->notification_created_at)->first();
                $driver = $this->drivers[$intent->channel->value] ?? new UnconfiguredChannelDriver(channel: $intent->channel);
                if ($user === null || $user->trashed() || $notification === null) {
                    $this->ackIntent(intent: $intent, token: $token, status: 'abandoned', ack: 'recipient-or-notification-unavailable');

                    continue;
                }
                if (! $this->isCurrentlyVisible(intent: $intent, parentId: (string) $user->id)) {
                    $this->ackIntent(intent: $intent, token: $token, status: 'abandoned', ack: 'parent-policy-denied');

                    continue;
                }
                $driver->deliver(user: $user, notification: $notification);
                $this->ackIntent(intent: $intent, token: $token, status: 'delivered', ack: $driver::class);
            } catch (\Throwable $exception) {
                $this->retryIntent(intent: $intent, token: $token);
            }
        }

        return count($intents);
    }

    public function deferParentNotification(string $parentId, string $schoolId, NotificationCategory $category, array $payload, DateTimeImmutable $dueAt, string $visibility, string $entityId): void
    {
        $this->tenant->assertSchool($schoolId);
        /** @var User|null $parent */
        $parent = User::query()->whereKey($parentId)->first();
        if ($parent === null) {
            return;
        }
        $notification = Notification::query()->create(['type' => $category->value, 'notifiable_type' => User::class, 'notifiable_id' => $parentId, 'data' => $payload, 'category' => $category, 'school_id' => $schoolId, 'delivered_in_digest' => false]);
        foreach ($this->preferences->resolve(user: $parent, category: $category) as $channel) {
            if (! $this->allowlist->allows(category: $category, channel: $channel, schoolId: $schoolId)) {
                continue;
            }
            NotificationDeliveryIntent::query()->create(['recipient_id' => $parentId, 'notification_id' => $notification->id, 'notification_created_at' => $notification->created_at, 'school_id' => $schoolId, 'school_key' => $schoolId, 'channel' => $channel, 'window_starts_at' => $dueAt, 'window_ends_at' => $dueAt, 'due_at' => $dueAt, 'parent_visibility' => $visibility, 'visibility_entity_id' => $entityId]);
        }
    }

    private function isCurrentlyVisible(NotificationDeliveryIntent $intent, string $parentId): bool
    {
        if ($intent->parent_visibility === null || $intent->visibility_entity_id === null) {
            return true;
        }

        if ($intent->school_id === null) {
            return false;
        }

        return (bool) $this->tenant->runForSchool(schoolId: $intent->school_id, operation: fn (): bool => match ($intent->parent_visibility) {
            'mark' => $this->visibility->marks(markIds: [$intent->visibility_entity_id], parentId: $parentId, at: new DateTimeImmutable)[$intent->visibility_entity_id] ?? false,
            'behavior' => $this->visibility->behavior(noteIds: [$intent->visibility_entity_id], parentId: $parentId, at: new DateTimeImmutable)[$intent->visibility_entity_id] ?? false,
            default => false,
        });
    }

    private function ackIntent(NotificationDeliveryIntent $intent, string $token, string $status, string $ack): void
    {
        NotificationDeliveryIntent::query()->whereKey($intent->id)->where('status', 'delivering')->where('claim_token', $token)->update([
            'status' => $status, 'delivered_at' => now(), 'driver_ack' => $ack, 'claim_token' => null, 'claimed_at' => null, 'updated_at' => now(),
        ]);
    }

    private function retryIntent(NotificationDeliveryIntent $intent, string $token): void
    {
        DB::transaction(function () use ($intent, $token): void {
            $locked = NotificationDeliveryIntent::query()->whereKey($intent->id)->where('status', 'delivering')->where('claim_token', $token)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            $attempts = $locked->attempts + 1;
            $locked->update([
                'status' => $attempts >= 8 ? 'dead' : 'pending', 'attempts' => $attempts,
                'due_at' => now()->addSeconds(min(3600, 5 * 2 ** ($attempts - 1))), 'claim_token' => null, 'claimed_at' => null, 'updated_at' => now(),
            ]);
        });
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
