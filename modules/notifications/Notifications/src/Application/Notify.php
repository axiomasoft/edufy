<?php

declare(strict_types=1);

namespace Notifications\Application;

use DateTimeImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Application\Ports\Identity\AccountReader;
use Notifications\Application\Ports\Platform\DataLifecycleRegistry;
use Notifications\Application\Ports\School\ParentVisibility;
use Notifications\Application\Ports\School\TransferNotifier;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationData;
use Notifications\Contracts\NotificationDeliveryData;
use Notifications\Contracts\NotificationProducer;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Infrastructure\Channels\UnconfiguredChannelDriver;
use Notifications\Infrastructure\Policy\ChannelAllowlist;

final readonly class Notify implements NotificationBus, TransferNotifier
{
    /** @param array<string, ChannelDriver> $drivers */
    public function __construct(
        private PreferenceResolver|false|null $preferences = null,
        private ChannelAllowlist|false|null $allowlist = null,
        private TenantContext|false|null $tenant = null,
        private AuditPort|false|null $audit = null,
        private ParentVisibility|false|null $visibility = null,
        private array $drivers = [],
        private AccountReader|false|null $accounts = null,
        private RecipientSettings|false|null $recipientSettings = null,
        private NotificationProducer|false|null $producer = null,
    ) {}

    /**
     * @param  list<string>  $userIds
     * @param  array<string, string>  $payload
     */
    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void
    {
        RuntimeOwnerAdmission::requireFor('notifications.delivery.transfer', 'notifications');
        $this->authorize(category: NotificationCategory::Enrollment);
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
        foreach (RuntimeOwnerAdmission::resolveCollaborator($this->accounts, AccountReader::class)->notificationRecipientIds(userIds: $userIds) as $recipientId) {
            $this->saveNotification(recipientId: $recipientId, category: NotificationCategory::Enrollment, payload: $payload, schoolId: $schoolId, deferDelivery: true);
        }
    }

    public function notify(string $recipientId, NotificationCategory|CategoryKey $category, array $payload, ?string $schoolId = null): NotificationData
    {
        RuntimeOwnerAdmission::requireFor('notifications.delivery.send', 'notifications');
        $this->authorize(category: $category);
        if (RuntimeOwnerAdmission::resolveCollaborator($this->accounts, AccountReader::class)->notificationRecipientIds(userIds: [$recipientId]) === []) {
            throw new \LogicException('Адресат недоступен.');
        }

        return $this->data(notification: $this->saveNotification(recipientId: $recipientId, category: $category, payload: $payload, schoolId: $schoolId, deferDelivery: false));
    }

    public function enqueueDigest(string $recipientId, ?string $schoolId, string $notificationId, DateTimeImmutable $notificationCreatedAt, DateTimeImmutable $windowStartsAt, DateTimeImmutable $windowEndsAt, array $channels): int
    {
        RuntimeOwnerAdmission::requireFor('notifications.digest.enqueue', 'notifications');
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
        $created = 0;
        foreach ($channels as $channel) {
            $intent = NotificationDeliveryIntent::query()->firstOrCreate([
                'dedup_key' => hash('sha256', implode(':', ['digest', $recipientId, $schoolId ?? 'platform', $windowStartsAt->getTimestamp(), $windowEndsAt->getTimestamp(), $channel->value])),
            ], [
                'recipient_id' => $recipientId, 'school_key' => $schoolId ?? 'platform',
                'window_starts_at' => $windowStartsAt, 'window_ends_at' => $windowEndsAt, 'channel' => $channel,
                'notification_id' => $notificationId, 'notification_created_at' => $notificationCreatedAt,
                'school_id' => $schoolId, 'due_at' => $windowEndsAt, 'kind' => 'digest',
            ]);
            $created += $intent->wasRecentlyCreated ? 1 : 0;
        }

        return $created;
    }

    public function sweepDigestIntents(int $limit = 100): int
    {
        RuntimeOwnerAdmission::requireFor('notifications.digest.relay', 'notifications');
        $limit = min(max($limit, 1), 1000);
        $count = 0;
        app(DataLifecycleRegistry::class)->forEachContext(operation: function () use ($limit, &$count): void {
            if ($count < $limit) {
                $count += $this->relayCurrentTenant(limit: $limit - $count);
            }
        });

        return $count;
    }

    private function relayCurrentTenant(int $limit): int
    {
        $token = (string) Str::uuid7();
        $ids = NotificationDeliveryIntent::query()->where('status', 'delivering')->where('claimed_at', '<=', now()->subMinutes(5))
            ->orderBy('claimed_at')->orderBy('id')->limit($limit)->pluck('id');
        if ($ids->count() < $limit) {
            $ids = $ids->concat(NotificationDeliveryIntent::query()->where('status', 'pending')->where('due_at', '<=', now())
                ->orderBy('due_at')->orderBy('id')->limit($limit - $ids->count())->pluck('id'));
        }
        $claimed = 0;
        foreach ($ids as $id) {
            $lockKey = (string) $id;
            // Сессионный lock на время сети: параллельный stale-claim не шлёт второй раз. dedup_key не меняется.
            $locked = DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 5102)) AS acquired', [$lockKey], useReadPdo: false);
            $acquired = is_object($locked) ? $locked->acquired : false;
            if ($acquired !== true && $acquired !== 1 && $acquired !== '1' && $acquired !== 't') {
                continue;
            }
            try {
                $intent = DB::transaction(function () use ($id, $token): ?NotificationDeliveryIntent {
                    $row = NotificationDeliveryIntent::query()->whereKey($id)->lockForUpdate()->first();
                    if (! $row instanceof NotificationDeliveryIntent) {
                        return null;
                    }
                    $stale = $row->status === 'delivering' && $row->claimed_at !== null && $row->claimed_at->lessThanOrEqualTo(now()->subMinutes(5));
                    $due = $row->status === 'pending' && $row->due_at->lessThanOrEqualTo(now());
                    if (! $stale && ! $due) {
                        return null;
                    }
                    $row->update(['status' => 'delivering', 'claim_token' => $token, 'claimed_at' => now()]);

                    return $row;
                });
                if (! $intent instanceof NotificationDeliveryIntent) {
                    continue;
                }
                $claimed++;
                try {
                    if (RuntimeOwnerAdmission::resolveCollaborator($this->accounts, AccountReader::class)->notificationRecipientIds(userIds: [$intent->recipient_id]) === []) {
                        $this->ackIntent(intent: $intent, token: $token, status: 'abandoned', ack: null);

                        continue;
                    }
                    if (! $this->isCurrentlyVisible(intent: $intent, parentId: $intent->recipient_id)) {
                        // Повторный policy check сохраняет намерение при изменении delay или временном споре.
                        $this->retryIntent(intent: $intent, token: $token, policyWait: true);

                        continue;
                    }
                    $notification = $intent->kind === 'parent' ? $this->materializeParent(intent: $intent, token: $token) : Notification::query()->where('id', $intent->notification_id)->where('created_at', $intent->notification_created_at)->first();
                    if ($notification === null) {
                        $this->ackIntent(intent: $intent, token: $token, status: 'abandoned', ack: null);

                        continue;
                    }
                    $payload = $this->deliveryPayload(notification: $notification, channel: $intent->channel);
                    if ($payload === null) {
                        $this->retryIntent(intent: $intent, token: $token, policyWait: true);

                        continue;
                    }
                    if ($intent->kind !== 'digest' && (! in_array($intent->channel, RuntimeOwnerAdmission::resolveCollaborator($this->preferences, PreferenceResolver::class)->resolve(recipientId: $intent->recipient_id, category: $notification->category), true)
                        || ! RuntimeOwnerAdmission::resolveCollaborator($this->allowlist, ChannelAllowlist::class)->allows(category: $notification->category, channel: $intent->channel, schoolId: $intent->school_id))) {
                        $this->ackIntent(intent: $intent, token: $token, status: 'abandoned', ack: null);

                        continue;
                    }
                    if ($intent->kind === 'parent' && RuntimeOwnerAdmission::resolveCollaborator($this->recipientSettings, RecipientSettings::class)->resolve(key: 'ntf.digest_mode', recipientId: $intent->recipient_id) === 'daily_digest') {
                        $this->ackIntent(intent: $intent, token: $token, status: 'digested', ack: null);

                        continue;
                    }
                    $driver = $this->drivers[$intent->channel->value] ?? new UnconfiguredChannelDriver(channel: $intent->channel);
                    $data = $this->data(notification: $notification, payload: $payload);
                    // Сеть вне транзакции; повтор после crash использует тот же idempotency key.
                    $ack = $driver->deliver(delivery: new NotificationDeliveryData(notification: $data, deliveryKey: $intent->dedup_key));
                    if ($ack === '' || strlen($ack) > 100) {
                        throw new \LogicException('Драйвер должен вернуть короткое устойчивое подтверждение.');
                    }
                    $this->ackIntent(intent: $intent, token: $token, status: 'delivered', ack: $ack);
                } catch (\Throwable $exception) {
                    if ($exception instanceof CapabilityUnavailable) {
                        throw $exception;
                    }
                    $this->retryIntent(intent: $intent, token: $token);
                }
            } finally {
                DB::selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 5102)) AS released', [$lockKey], useReadPdo: false);
            }
        }

        return $claimed;
    }

    public function deferParentNotification(string $parentId, string $schoolId, NotificationCategory|CategoryKey $category, array $payload, DateTimeImmutable $dueAt, string $visibility, string $entityId): void
    {
        RuntimeOwnerAdmission::requireFor('notifications.delivery.parent', 'notifications');
        $this->authorize(category: $category);
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
        if (RuntimeOwnerAdmission::resolveCollaborator($this->accounts, AccountReader::class)->notificationRecipientIds(userIds: [$parentId]) === []) {
            return;
        }
        foreach (RuntimeOwnerAdmission::resolveCollaborator($this->preferences, PreferenceResolver::class)->resolve(recipientId: $parentId, category: $category) as $channel) {
            if (! RuntimeOwnerAdmission::resolveCollaborator($this->allowlist, ChannelAllowlist::class)->allows(category: $category, channel: $channel, schoolId: $schoolId)) {
                continue;
            }
            $eventId = $payload['event_id'] ?? null;
            if (! is_string($eventId) || $eventId === '') {
                throw new \LogicException('Отложенное уведомление требует event_id.');
            }
            NotificationDeliveryIntent::query()->firstOrCreate([
                'dedup_key' => hash('sha256', implode(':', ['parent', $parentId, $schoolId, $eventId, $visibility, $entityId, $channel->value])),
            ], [
                'recipient_id' => $parentId, 'school_id' => $schoolId, 'school_key' => $schoolId,
                'channel' => $channel, 'window_starts_at' => $dueAt, 'window_ends_at' => $dueAt, 'due_at' => $dueAt,
                'parent_visibility' => $visibility, 'visibility_entity_id' => $entityId,
                'kind' => 'parent', 'payload' => $payload, 'category' => $category,
            ]);
        }
    }

    private function materializeParent(NotificationDeliveryIntent $intent, string $token): ?Notification
    {
        return DB::transaction(function () use ($intent, $token): ?Notification {
            $locked = NotificationDeliveryIntent::query()->whereKey($intent->id)->where('status', 'delivering')->where('claim_token', $token)->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }
            if ($locked->notification_id !== null) {
                return Notification::query()->where('id', $locked->notification_id)->where('created_at', $locked->notification_created_at)->first();
            }
            $eventId = $locked->payload['event_id'] ?? null;
            $category = $locked->category;
            if (! is_string($eventId) || $eventId === '' || $category === null) {
                throw new \LogicException('Неполный parent intent.');
            }
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['parent-notification:'.$locked->recipient_id.':'.$eventId]);
            $notification = Notification::query()->where('notifiable_id', $locked->recipient_id)
                ->whereJsonContains(column: 'data', value: ['event_id' => $eventId])
                ->first();
            $notification ??= Notification::query()->create([
                'type' => $category->value, 'notifiable_type' => 'Identity\\Domain\\Models\\User', 'notifiable_id' => $locked->recipient_id,
                'data' => [...$locked->payload, 'parent_visibility' => $locked->parent_visibility, 'visibility_entity_id' => $locked->visibility_entity_id],
                'category' => $category, 'school_id' => $locked->school_id,
            ]);
            $locked->update(['notification_id' => $notification->id, 'notification_created_at' => $notification->created_at]);

            return $notification;
        });
    }

    private function isCurrentlyVisible(NotificationDeliveryIntent $intent, string $parentId): bool
    {
        return $this->entityVisible(visibility: $intent->parent_visibility, entityId: $intent->visibility_entity_id, parentId: $parentId);
    }

    private function entityVisible(?string $visibility, ?string $entityId, string $parentId): bool
    {
        if ($visibility === null) {
            return true;
        }
        if ($entityId === null || RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId() === null) {
            return false;
        }

        return match ($visibility) {
            'mark' => RuntimeOwnerAdmission::resolveCollaborator($this->visibility, ParentVisibility::class)->marks(markIds: [$entityId], parentId: $parentId, at: now()->toDateTimeImmutable())[$entityId] ?? false,
            'behavior' => RuntimeOwnerAdmission::resolveCollaborator($this->visibility, ParentVisibility::class)->behavior(noteIds: [$entityId], parentId: $parentId, at: now()->toDateTimeImmutable())[$entityId] ?? false,
            default => false,
        };
    }

    private function notificationVisible(Notification $notification): bool
    {
        $visibility = $notification->data['parent_visibility'] ?? null;
        $entityId = $notification->data['visibility_entity_id'] ?? null;
        if ($visibility === null) {
            $legacy = NotificationDeliveryIntent::query()->where('kind', 'parent')->where('notification_id', $notification->id)
                ->where('notification_created_at', $notification->created_at)->first();
            $visibility = $legacy?->parent_visibility;
            $entityId = $legacy?->visibility_entity_id;
        }
        if (($visibility !== null && ! is_string($visibility)) || ($entityId !== null && ! is_string($entityId))) {
            return false;
        }

        return $this->entityVisible(visibility: $visibility, entityId: $entityId, parentId: $notification->notifiable_id);
    }

    /** @return array<string, mixed>|null */
    private function deliveryPayload(Notification $notification, NotificationChannel $channel): ?array
    {
        if ($notification->type !== 'notifications.digest') {
            return $this->notificationVisible(notification: $notification) ? $notification->data : null;
        }
        // Старые подготовленные digest содержат только IDs: неоднозначную партицию не отправляем.
        $keys = $notification->data['notification_keys'] ?? null;
        if ($keys === null) {
            $ids = $notification->data['notification_ids'] ?? [];
            if (! is_array($ids)) {
                throw new \LogicException('Неверные legacy digest IDs.');
            }
            $keys = [];
            foreach ($ids as $id) {
                if (! is_string($id)) {
                    throw new \LogicException('Неверный legacy source ID.');
                }
                $sources = Notification::query()->where('id', $id)->where('notifiable_id', $notification->notifiable_id)
                    ->where('type', '!=', 'notifications.digest')->limit(2)->get();
                if ($sources->count() !== 1) {
                    return null;
                }
                $source = $sources->sole();
                $keys[] = ['id' => $source->id, 'created_at' => $source->created_at->format(DATE_ATOM)];
            }
        }
        if (! is_array($keys)) {
            throw new \LogicException('Неверный digest payload.');
        }
        $visible = [];
        foreach ($keys as $key) {
            if (! is_array($key) || ! isset($key['id'], $key['created_at']) || ! is_string($key['id']) || ! is_string($key['created_at'])) {
                throw new \LogicException('Digest требует полный source key.');
            }
            $source = Notification::query()->where('id', $key['id'])->where('created_at', $key['created_at'])
                ->where('notifiable_id', $notification->notifiable_id)->where('type', '!=', 'notifications.digest')->first();
            if ($source === null || ! in_array($channel, RuntimeOwnerAdmission::resolveCollaborator($this->preferences, PreferenceResolver::class)->resolve(recipientId: $notification->notifiable_id, category: $source->category), true)
                || ! RuntimeOwnerAdmission::resolveCollaborator($this->allowlist, ChannelAllowlist::class)->allows(category: $source->category, channel: $channel, schoolId: $notification->school_id)) {
                continue;
            }
            if ($this->notificationVisible(notification: $source)) {
                $visible[] = $key;
            }
        }
        if ($visible === []) {
            return null;
        }

        return [...$notification->data, 'notification_keys' => $visible, 'notification_ids' => array_column($visible, 'id')];
    }

    private function ackIntent(NotificationDeliveryIntent $intent, string $token, string $status, ?string $ack): void
    {
        NotificationDeliveryIntent::query()->whereKey($intent->id)->where('status', 'delivering')->where('claim_token', $token)->update([
            'status' => $status, 'delivered_at' => $status === 'delivered' ? now() : null,
            'driver_ack' => $ack, 'claim_token' => null, 'claimed_at' => null,
        ]);
    }

    private function retryIntent(NotificationDeliveryIntent $intent, string $token, bool $policyWait = false): void
    {
        DB::transaction(function () use ($intent, $token, $policyWait): void {
            $locked = NotificationDeliveryIntent::query()->whereKey($intent->id)->where('status', 'delivering')->where('claim_token', $token)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            $attempts = $locked->attempts + ($policyWait ? 0 : 1);
            $locked->update([
                'status' => $attempts >= 8 ? 'dead' : 'pending', 'attempts' => $attempts,
                'due_at' => now()->addSeconds($policyWait ? 300 : min(3600, 5 * 2 ** ($attempts - 1))),
                'claim_token' => null, 'claimed_at' => null,
            ]);
        });
    }

    private function authorize(NotificationCategory|CategoryKey $category): void
    {
        $producer = RuntimeOwnerAdmission::resolveCollaborator($this->producer, NotificationProducer::class);
        app(CategoryRegistry::class)->assertEmitter(category: $category, moduleShort: $producer->module());
    }

    /** @param array<string, mixed> $payload */
    private function saveNotification(string $recipientId, NotificationCategory|CategoryKey $category, array $payload, ?string $schoolId, bool $deferDelivery): Notification
    {
        $resolvedSchoolId = $schoolId ?? RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId();
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $resolvedSchoolId);
        $notification = Notification::query()->create(attributes: [
            'type' => $category->value, 'notifiable_type' => 'Identity\\Domain\\Models\\User', 'notifiable_id' => $recipientId,
            'data' => $payload, 'category' => $category, 'school_id' => $resolvedSchoolId, 'delivered_in_digest' => false,
        ]);
        $dailyDigest = RuntimeOwnerAdmission::resolveCollaborator($this->recipientSettings, RecipientSettings::class)->resolve(key: 'ntf.digest_mode', recipientId: $recipientId) === 'daily_digest';
        foreach (RuntimeOwnerAdmission::resolveCollaborator($this->preferences, PreferenceResolver::class)->resolve(recipientId: $recipientId, category: $category) as $channel) {
            if (! RuntimeOwnerAdmission::resolveCollaborator($this->allowlist, ChannelAllowlist::class)->allows(category: $category, channel: $channel, schoolId: $resolvedSchoolId)) {
                $this->auditRejectedChannel(notification: $notification, channel: $channel, schoolId: $resolvedSchoolId, category: $category);

                continue;
            }
            if (! app(CategoryRegistry::class)->definition(category: $category)->isCrisisFloor && $dailyDigest) {
                continue;
            }
            $driver = $this->drivers[$channel->value] ?? new UnconfiguredChannelDriver(channel: $channel);
            $delivery = new NotificationDeliveryData(notification: $this->data(notification: $notification), deliveryKey: $notification->id.':'.$notification->created_at->format(DATE_ATOM).':'.$channel->value);
            if ($deferDelivery) {
                if ($driver instanceof UnconfiguredChannelDriver) {
                    $driver->deliver(delivery: $delivery);
                }
                DB::afterCommit(fn (): string => $driver->deliver(delivery: $delivery));
            } else {
                $driver->deliver(delivery: $delivery);
            }
        }

        return $notification;
    }

    /** @param array<string, mixed>|null $payload */
    private function data(Notification $notification, ?array $payload = null): NotificationData
    {
        return new NotificationData(id: $notification->id, createdAt: $notification->created_at->toDateTimeImmutable(), recipientId: $notification->notifiable_id, category: $notification->category->value, payload: $payload ?? $notification->data, schoolId: $notification->school_id, deliveredInDigest: (bool) $notification->delivered_in_digest);
    }

    private function auditRejectedChannel(Notification $notification, NotificationChannel $channel, ?string $schoolId, NotificationCategory|CategoryKey $category): void
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(record: new AuditRecord(
            action: 'notifications.channel_rejected',
            schoolId: $schoolId,
            objectType: Notification::class,
            objectId: $notification->id,
            payload: ['category' => $category->value, 'channel' => $channel->value],
        ));
    }
}
