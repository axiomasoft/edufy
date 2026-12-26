<?php

declare(strict_types=1);

namespace Notifications\Application\Consumers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Notifications\Application\Ports\Community\RealtimeAlertPort;

final readonly class SweepPendingRealtimeDeliveryIntents
{
    public function __construct(private RealtimeAlertPort $community) {}

    public function sweep(int $limit = 20): int
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Realtime delivery requires committed intents.');
        }

        $delivered = 0;
        for ($i = 0; $i < $limit && ($job = $this->claim()) !== null; $i++) {
            $delivered += (int) $job->handle($this->community);
        }

        return $delivered;
    }

    private function claim(): ?DispatchRealtimeDeliveryIntentJob
    {
        return DB::transaction(static function (): ?DispatchRealtimeDeliveryIntentJob {
            $now = now();
            $intent = DB::table(DispatchRealtimeDeliveryIntentJob::TABLE)
                ->where('status', 'pending')->where('next_attempt_at', '<=', $now)
                ->orderBy('next_attempt_at')->orderBy('id')
                ->lock('FOR UPDATE SKIP LOCKED')->first()
                ?? DB::table(DispatchRealtimeDeliveryIntentJob::TABLE)
                    ->where('status', 'leased')->where('lease_until', '<=', $now)
                    ->orderBy('next_attempt_at')->orderBy('id')
                    ->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($intent === null) {
                return null;
            }

            $token = (string) Str::uuid();
            DB::table(DispatchRealtimeDeliveryIntentJob::TABLE)->where('id', $intent->id)->update([
                'status' => 'leased',
                'lease_token' => $token,
                'lease_until' => $now->copy()->addSeconds(60),
                'attempts' => $intent->attempts + 1,
            ]);

            return new DispatchRealtimeDeliveryIntentJob($intent->id, $token);
        });
    }
}
