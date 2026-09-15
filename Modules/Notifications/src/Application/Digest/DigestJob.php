<?php

declare(strict_types=1);

namespace Notifications\Application\Digest;

use DateTimeImmutable;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Models\Notification;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;

final readonly class DigestJob
{
    public function __construct(
        private SettingsPort $settings,
        private DeterministicJitter $jitter,
        private TenantContext $tenant,
    ) {}

    public function run(DateTimeImmutable $now): int
    {
        $count = 0;
        foreach (School::query()->pluck('id') as $schoolId) {
            $count += $this->tenant->runForSchool(
                schoolId: $schoolId,
                operation: fn (): int => $this->deliverForCurrentTenant(now: $now),
            );
        }

        return $count + $this->tenant->runPlatform(
            operation: fn (): int => $this->deliverForCurrentTenant(now: $now),
        );
    }

    private function deliverForCurrentTenant(DateTimeImmutable $now): int
    {
        $count = 0;
        $userIds = Notification::query()->whereNull('read_at')->where('delivered_in_digest', false)
            ->where('category', '!=', NotificationCategory::Crisis->value)->distinct()->pluck('notifiable_id');

        foreach ($userIds as $userId) {
            $count += $this->deliverForUser(userId: $userId, now: $now) ? 1 : 0;
        }

        return $count;
    }

    private function deliverForUser(string $userId, DateTimeImmutable $now): bool
    {
        if ($this->settings->resolve(key: 'ntf.digest_mode', scopeIds: ['user' => $userId]) !== 'daily_digest') {
            return false;
        }
        $sendHour = (int) $this->settings->resolve(key: 'ntf.digest_send_hour', scopeIds: ['user' => $userId]);
        $jitter = (int) $this->settings->resolve(key: 'ntf.digest_send_jitter_minutes', scopeIds: ['user' => $userId]);
        if ($now->format('G') !== (string) $sendHour || (int) $now->format('i') !== $this->jitter->minutes(userId: $userId, maximum: $jitter)) {
            return false;
        }
        $hours = (int) $this->settings->resolve(key: 'ntf.digest_window_hours', scopeIds: ['user' => $userId]);
        $window = DigestWindow::endingAt(endsAt: $now, hours: $hours);

        return DB::transaction(function () use ($userId, $window): bool {
            $notifications = Notification::query()->where('notifiable_type', User::class)->where('notifiable_id', $userId)
                ->whereNull('read_at')->where('delivered_in_digest', false)->where('category', '!=', NotificationCategory::Crisis->value)
                ->whereBetween('created_at', [$window->startsAt, $window->endsAt])->lockForUpdate()->get();
            if ($notifications->isEmpty()) {
                return false;
            }

            $first = $notifications->firstOrFail();
            Notification::query()->create([
                'type' => 'notifications.digest',
                'notifiable_type' => User::class,
                'notifiable_id' => $userId,
                'data' => [
                    'digest' => true,
                    'window_start' => $window->startsAt->format(DATE_ATOM),
                    'window_end' => $window->endsAt->format(DATE_ATOM),
                    'notification_ids' => $notifications->modelKeys(),
                ],
                'category' => $first->category,
                'school_id' => $first->school_id,
                'delivered_in_digest' => true,
            ]);
            Notification::query()->whereKey($notifications->modelKeys())->update(['delivered_in_digest' => true, 'updated_at' => now()]);

            return true;
        });
    }
}
