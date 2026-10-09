<?php

declare(strict_types=1);

namespace Notifications\Application\Digest;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use DateTimeImmutable;
use Notifications\Application\Ports\Identity\AccountReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Notifications\Application\RecipientSettings;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class DigestJob
{
    public function __construct(
        private DeterministicJitter|false|null $jitter = null,
        private TenantContext|false|null $tenant = null,
        private NotificationBus|false|null $notifications = null,
        private PreferenceResolver|false|null $preferences = null,
        private RecipientSettings|false|null $recipientSettings = null,
        private AccountReader|false|null $accounts = null,
        private ChannelAllowlist|false|null $allowlist = null,
        private LifecycleSchoolDirectory|false|null $schools = null,
    ) {}

    public function run(DateTimeImmutable $now): int
    {
        NotificationsAdmission::require('notifications.digest.prepare');
        $count = 0;
        foreach (NotificationsAdmission::resolve($this->schools, \Notifications\Application\Ports\Platform\LifecycleSchoolDirectory::class)->schoolIds() as $schoolId) {
            $delivered = NotificationsAdmission::resolve($this->tenant, \Edufy\Kernel\Tenancy\TenantContext::class)->runForSchool(schoolId: $schoolId, operation: fn (): int => $this->deliverForCurrentTenant(now: $now));
            $count += $delivered;
        }

        $platform = NotificationsAdmission::resolve($this->tenant, \Edufy\Kernel\Tenancy\TenantContext::class)->runPlatform(operation: fn (): int => $this->deliverForCurrentTenant(now: $now));

        return $count + $platform;
    }

    private function deliverForCurrentTenant(DateTimeImmutable $now): int
    {
        $count = 0;
        $after = null;
        do {
            $query = Notification::query()->whereNull('read_at')->where('delivered_in_digest', false)
                ->whereNotIn('category', NotificationCategoryRecord::query()->where('is_crisis_floor', true)->select('key'))->where('created_at', '<=', $now);
            if ($after !== null) {
                $query->where('notifiable_id', '>', $after);
            }
            /** @var list<string> $userIds */
            $userIds = $query->distinct()->orderBy('notifiable_id')->limit(100)->pluck('notifiable_id')->all();
            foreach (NotificationsAdmission::resolve($this->accounts, \Notifications\Application\Ports\Identity\AccountReader::class)->notificationRecipientIds(userIds: $userIds) as $userId) {
                try {
                    $count += $this->deliverForUser(userId: $userId, now: $now) ? 1 : 0;
                } catch (\Throwable $exception) {
                if ($exception instanceof \Edufy\Runtime\CapabilityUnavailable) {
                    throw $exception;
                }
                    Log::warning('Не удалось подготовить digest; продолжить остальных адресатов.', ['recipient_id' => $userId, 'exception' => $exception::class]);
                }
            }
            $after = $userIds === [] ? null : $userIds[array_key_last($userIds)];
        } while (count($userIds) === 100);

        return $count;
    }

    private function deliverForUser(string $userId, DateTimeImmutable $now): bool
    {
        if (NotificationsAdmission::resolve($this->recipientSettings, \Notifications\Application\RecipientSettings::class)->resolve(key: 'ntf.digest_mode', recipientId: $userId) !== 'daily_digest') {
            return false;
        }
        $sendHour = NotificationsAdmission::resolve($this->recipientSettings, \Notifications\Application\RecipientSettings::class)->integer(key: 'ntf.digest_send_hour', recipientId: $userId);
        $jitter = NotificationsAdmission::resolve($this->recipientSettings, \Notifications\Application\RecipientSettings::class)->integer(key: 'ntf.digest_send_jitter_minutes', recipientId: $userId);
        if ((int) $now->format('G') !== $sendHour || (int) $now->format('i') !== NotificationsAdmission::resolve($this->jitter, \Notifications\Application\Digest\DeterministicJitter::class)->minutes(userId: $userId, maximum: $jitter)) {
            return false;
        }
        $hours = NotificationsAdmission::resolve($this->recipientSettings, \Notifications\Application\RecipientSettings::class)->integer(key: 'ntf.digest_window_hours', recipientId: $userId);
        $window = DigestWindow::endingAt(endsAt: $now->setTime($sendHour, (int) $now->format('i'), 0), hours: $hours);

        return DB::transaction(function () use ($userId, $window): bool {
            $schoolId = NotificationsAdmission::resolve($this->tenant, \Edufy\Kernel\Tenancy\TenantContext::class)->schoolId();
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['digest:'.$userId.':'.($schoolId ?? 'platform').':'.$window->endsAt->getTimestamp()]);
            if (NotificationDeliveryIntent::query()->where('kind', 'digest')->where('recipient_id', $userId)
                ->where('window_starts_at', $window->startsAt)->where('window_ends_at', $window->endsAt)->exists()) {
                return false;
            }
            // Хвост после сбоя или ограниченной пачки сохраняется до следующего окна, включая старые unread.
            $channels = [];
            $selected = [];
            $cursor = null;
            do {
                $query = Notification::query()->where('notifiable_type', 'Identity\\Domain\\Models\\User')->where('notifiable_id', $userId)
                    ->whereNull('read_at')->where('delivered_in_digest', false)->whereNotIn('category', NotificationCategoryRecord::query()->where('is_crisis_floor', true)->select('key'))
                    ->where('created_at', '<=', $window->endsAt)->orderBy('created_at')->orderBy('id');
                $sources = $cursor === null
                    ? (clone $query)->limit(200)->get()
                    : (clone $query)->where('created_at', '>', $cursor[0])->limit(200)->get()
                        ->concat((clone $query)->where('created_at', '=', $cursor[0])->where('id', '>', $cursor[1])->limit(200)->get())
                        ->sortBy(fn (Notification $source): string => $this->cursorKey(source: $source))
                        ->values()
                        ->take(200);
                foreach ($sources as $source) {
                    $cursor = [$source->getRawOriginal('created_at'), $source->id];
                    if (NotificationDeliveryIntent::query()->where('kind', 'parent')->where('notification_id', $source->id)
                        ->where('notification_created_at', $source->created_at)->whereIn('status', ['pending', 'delivering'])->exists()) {
                        continue;
                    }
                    $eligible = false;
                    foreach (NotificationsAdmission::resolve($this->preferences, \Notifications\Contracts\PreferenceResolver::class)->resolve(recipientId: $userId, category: $source->category) as $channel) {
                        if (NotificationsAdmission::resolve($this->allowlist, \Notifications\Infrastructure\Policy\ChannelAllowlist::class)->allows(category: $source->category, channel: $channel, schoolId: $schoolId)) {
                            $channels[$channel->value] = $channel;
                            $eligible = true;
                        }
                    }
                    if ($eligible) {
                        $selected[] = $source;
                    }
                    if (count($selected) === 200) {
                        break;
                    }
                }
            } while ($sources->count() === 200 && count($selected) < 200);
            if ($selected === []) {
                return false;
            }
            $digest = Notification::query()->create([
                'type' => 'notifications.digest', 'notifiable_type' => 'Identity\\Domain\\Models\\User', 'notifiable_id' => $userId,
                'data' => [
                    'digest' => true, 'window_start' => $window->startsAt->format(DATE_ATOM), 'window_end' => $window->endsAt->format(DATE_ATOM),
                    'notification_ids' => array_map(static fn (Notification $source): string => $source->id, $selected),
                    'notification_keys' => array_map(static fn (Notification $source): array => ['id' => $source->id, 'created_at' => $source->created_at->format(DATE_ATOM)], $selected),
                ],
                'category' => $selected[0]->category, 'school_id' => $schoolId, 'delivered_in_digest' => true,
            ]);
            $intents = NotificationsAdmission::resolve($this->notifications, \Notifications\Contracts\NotificationBus::class)->enqueueDigest(recipientId: $userId, schoolId: $schoolId, notificationId: $digest->id,
                notificationCreatedAt: $digest->created_at->toDateTimeImmutable(), windowStartsAt: $window->startsAt, windowEndsAt: $window->endsAt, channels: array_values($channels));
            if ($intents === 0) {
                throw new \LogicException('Digest без durable intent не меняет источники.');
            }
            foreach ($selected as $source) {
                Notification::query()->where('id', $source->id)->where('created_at', $source->created_at)->update(['delivered_in_digest' => true, 'updated_at' => now()]);
            }

            return true;
        });
    }

    private function cursorKey(Notification $source): string
    {
        $createdAt = $source->getRawOriginal('created_at');
        if (! is_string($createdAt)) {
            throw new \LogicException('Notification created_at must be a stored string.');
        }

        return $createdAt.'|'.$source->id;
    }
}
