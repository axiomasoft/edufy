<?php

declare(strict_types=1);

namespace Messenger\Application\Realtime;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final readonly class SweepRealtimePublishIntents
{
    private const TABLE = 'msg_realtime_publish_intents';

    public function __construct(private RealtimeAlertPublisher $publisher) {}

    public function sweep(int $limit = 20): int
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Realtime publishing requires a committed intent.');
        }

        $published = 0;
        for ($i = 0; $i < $limit && ($intent = $this->claim()) !== null; $i++) {
            $update = DB::table(self::TABLE)->where('delivery_intent_id', $intent->delivery_intent_id)
                ->where('status', 'leased')->where('lease_token', $intent->lease_token);
            $result = ['lease_token' => null, 'lease_until' => null];

            try {
                $payload = json_decode($intent->payload, true, flags: JSON_THROW_ON_ERROR);
                $this->publisher->publish(
                    $intent->delivery_intent_id,
                    $intent->channel_name,
                    ['delivery_intent_id' => $intent->delivery_intent_id, 'source_event_id' => $intent->source_event_id] + $payload,
                );
            } catch (Throwable $failure) {
                Log::warning('community.realtime.publish_retry', ['delivery_intent_id' => $intent->delivery_intent_id, 'exception' => $failure::class]);
                $update->update($result + [
                    'status' => 'pending',
                    'next_attempt_at' => now()->addSeconds(min(3600, 2 ** min(12, $intent->attempts))),
                ]);

                continue;
            }

            $published += $update->update($result + ['status' => 'published']);
        }

        return $published;
    }

    private function claim(): ?object
    {
        return DB::transaction(static function (): ?object {
            $now = now();
            $intent = DB::table(self::TABLE)
                ->where('status', 'pending')->where('next_attempt_at', '<=', $now)
                ->orderBy('next_attempt_at')->orderBy('delivery_intent_id')
                ->lock('FOR UPDATE SKIP LOCKED')->first()
                ?? DB::table(self::TABLE)
                    ->where('status', 'leased')->where('lease_until', '<=', $now)
                    ->orderBy('next_attempt_at')->orderBy('delivery_intent_id')
                    ->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($intent === null) {
                return null;
            }

            $intent->lease_token = (string) Str::uuid();
            $intent->attempts++;
            DB::table(self::TABLE)->where('delivery_intent_id', $intent->delivery_intent_id)->update([
                'status' => 'leased',
                'lease_token' => $intent->lease_token,
                'lease_until' => $now->copy()->addSeconds(60),
                'attempts' => $intent->attempts,
            ]);

            return $intent;
        });
    }
}
