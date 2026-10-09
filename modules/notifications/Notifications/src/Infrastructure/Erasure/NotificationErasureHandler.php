<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Erasure;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

final readonly class NotificationErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry|false|null $registry = null) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        NotificationsAdmission::require('notifications.lifecycle.erase');
        /** @var int $preferences */
        $preferences = NotificationPreference::query()->where('user_id', $subjectUserId)->delete();
        $count = 0;
        $intents = 0;
        NotificationsAdmission::resolve($this->registry, \Notifications\Application\Ports\Platform\DataLifecycleRegistry::class)->forEachContext(operation: function () use ($subjectUserId, $deadline, &$count, &$intents): void {
            foreach (['recipient', 'payload'] as $selection) {
                $query = NotificationDeliveryIntent::query();
                if ($selection === 'recipient') {
                    $intents += $query->where('recipient_id', $subjectUserId)->update(['status' => 'abandoned', 'payload' => '{}', 'claim_token' => null, 'claimed_at' => null, 'driver_ack' => null]);
                } else {
                    $afterId = null;
                    do {
                        $this->assertWithinDeadline(deadline: $deadline);
                        $payloadQuery = NotificationDeliveryIntent::query()->where('recipient_id', '!=', $subjectUserId)->orderBy('id');
                        if ($afterId !== null) {
                            $payloadQuery->where('id', '>', $afterId);
                        }
                        $batch = $payloadQuery->limit(100)->get();
                        foreach ($batch as $intent) {
                            $afterId = $intent->id;
                            if (! $this->mentionsSubject(payload: $intent->payload, subjectUserId: $subjectUserId)) {
                                continue;
                            }
                            $intents += NotificationDeliveryIntent::query()->whereKey($intent->id)->update(['status' => 'abandoned', 'payload' => '{}', 'claim_token' => null, 'claimed_at' => null, 'driver_ack' => null]);
                        }
                    } while ($batch->count() === 100);
                }
            }
            // Два целевых прохода: получатель и упоминание субъекта в payload.
            // Очищенные строки пропускаются в PHP; курсор всегда двигается, повтор не зацикливается.
            foreach (['recipient', 'payload'] as $selection) {
                $after = null;
                do {
                    $this->assertWithinDeadline(deadline: $deadline);
                    $query = Notification::query()->orderBy('created_at')->orderBy('id');
                    if ($selection === 'recipient') {
                        $query->where('notifiable_id', $subjectUserId);
                    } else {
                        $query->where('notifiable_id', '!=', $subjectUserId);
                    }
                    $rows = $after === null
                        ? (clone $query)->limit(100)->get()
                        : (clone $query)->where('created_at', '>', $after[0])->limit(100)->get()
                            ->concat((clone $query)->where('created_at', '=', $after[0])->where('id', '>', $after[1])->limit(100)->get())
                            ->sortBy(fn (Notification $notification): string => $this->cursorKey(notification: $notification))
                            ->values()
                            ->take(100);
                    /** @var Notification $notification */
                    foreach ($rows as $notification) {
                        $after = [$notification->getRawOriginal('created_at'), $notification->id];
                        if ($notification->data === [] || ($selection === 'payload' && ! $this->mentionsSubject(payload: $notification->data, subjectUserId: $subjectUserId))) {
                            continue;
                        }
                        $count += (int) Notification::query()->whereKey($notification->id)->where('created_at', $after[0])->update(['data' => '{}']);
                    }
                } while ($rows->count() === 100);
            }
        });

        return new ErasureReport(action: 'anonymize', counts: ['preferences_deleted' => $preferences, 'notifications_anonymized' => $count, 'delivery_intents_abandoned' => $intents]);
    }

    private function assertWithinDeadline(?float $deadline): void
    {
        if ($deadline !== null && microtime(true) >= $deadline) {
            throw new \LogicException('Erasure time budget exhausted; retry.');
        }
    }

    private function cursorKey(Notification $notification): string
    {
        $createdAt = $notification->getRawOriginal('created_at');
        if (! is_string($createdAt)) {
            throw new \LogicException('Notification created_at must be a stored string.');
        }

        return $createdAt.'|'.$notification->id;
    }

    private function mentionsSubject(mixed $payload, string $subjectUserId): bool
    {
        if (is_string($payload)) {
            return str_contains($payload, $subjectUserId);
        }
        if (! is_array($payload)) {
            return false;
        }
        foreach ($payload as $value) {
            if ($this->mentionsSubject(payload: $value, subjectUserId: $subjectUserId)) {
                return true;
            }
        }

        return false;
    }
}
