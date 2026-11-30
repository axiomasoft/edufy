<?php

declare(strict_types=1);

namespace Notifications\Application\Consumers;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Notifications\Application\Ports\Community\RealtimeAlertPort;
use Throwable;

final class DispatchRealtimeDeliveryIntentJob implements ShouldQueue
{
    public const TABLE = 'ntf_realtime_delivery_intents';

    // Lease expiry and backoff in the intent table own retries.
    public int $tries = 1;

    public function __construct(public readonly string $id, public readonly string $leaseToken) {}

    public function handle(RealtimeAlertPort $community): bool
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Realtime delivery requires a committed intent.');
        }

        $owned = DB::table(self::TABLE)->where('id', $this->id)
            ->where('status', 'leased')->where('lease_token', $this->leaseToken);
        $intent = (clone $owned)->where('lease_until', '>', now())->first();
        if ($intent === null) {
            return false;
        }

        $released = ['lease_token' => null, 'lease_until' => null];
        try {
            $community->publish(
                $intent->id, $intent->source_event_id, $intent->recipient_id, $intent->tenant_key,
                json_decode($intent->payload, true, flags: JSON_THROW_ON_ERROR),
            );
        } catch (Throwable $failure) {
            Log::warning('notifications.realtime.delivery_retry', ['delivery_intent_id' => $intent->id, 'exception' => $failure::class]);
            $owned->update($released + [
                'status' => 'pending',
                'next_attempt_at' => now()->addSeconds(min(3600, 2 ** min(12, $intent->attempts))),
            ]);

            return false;
        }

        return $owned->update($released + ['status' => 'delivered']) === 1;
    }
}
