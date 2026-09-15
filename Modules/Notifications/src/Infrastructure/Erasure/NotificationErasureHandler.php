<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Erasure;

use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;

final readonly class NotificationErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        /** @var int $preferences */
        $preferences = NotificationPreference::query()->where('user_id', $subjectUserId)->delete();
        $count = 0;
        $intents = 0;
        $this->registry->forEachContext(operation: function () use ($subjectUserId, $deadline, &$count, &$intents): void {
            foreach (['recipient', 'payload'] as $selection) {
                $query = NotificationDeliveryIntent::query();
                if ($selection === 'recipient') {
                    $query->where('recipient_id', $subjectUserId);
                } else {
                    $query->where('recipient_id', '!=', $subjectUserId)->whereRaw(sql: 'payload::text ILIKE ?', bindings: ['%'.$subjectUserId.'%']);
                }
                $intents += $query->update(['status' => 'abandoned', 'payload' => '{}', 'claim_token' => null, 'claimed_at' => null, 'driver_ack' => null]);
            }
            // Два целевых прохода: получатель и упоминание субъекта в payload.
            // Очищенные строки исключены: повтор продолжает с оставшегося хвоста.
            foreach (['recipient', 'payload'] as $selection) {
                $after = null;
                do {
                    if ($deadline !== null && microtime(true) >= $deadline) {
                        throw new \LogicException('Erasure time budget exhausted; retry.');
                    }
                    $query = Notification::query()->whereRaw(sql: 'data <> ?::jsonb', bindings: ['{}'])->orderBy('created_at')->orderBy('id');
                    if ($selection === 'recipient') {
                        $query->where('notifiable_id', $subjectUserId);
                    } else {
                        $query->whereRaw(sql: 'data::text ILIKE ?', bindings: ['%'.$subjectUserId.'%']);
                    }
                    if ($after !== null) {
                        $query->whereRaw(sql: '(created_at, id) > (?, ?)', bindings: $after);
                    }
                    $rows = $query->limit(100)->get();
                    /** @var Notification $notification */
                    foreach ($rows as $notification) {
                        $after = [$notification->getRawOriginal('created_at'), $notification->id];
                        $count += (int) Notification::query()->whereKey($notification->id)->where('created_at', $after[0])->whereRaw(sql: 'data <> ?::jsonb', bindings: ['{}'])->update(['data' => '{}']);
                    }
                } while ($rows->count() === 100);
            }
        });

        return new ErasureReport(action: 'anonymize', counts: ['preferences_deleted' => $preferences, 'notifications_anonymized' => $count, 'delivery_intents_abandoned' => $intents]);
    }
}
