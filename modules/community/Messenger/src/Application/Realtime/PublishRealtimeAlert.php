<?php

declare(strict_types=1);

namespace Messenger\Application\Realtime;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;

final class PublishRealtimeAlert
{
    /** @param array{event_name: string, entity_ref: string} $alert */
    public function persist(string $deliveryId, string $sourceId, string $recipientId, string $tenantKey, array $alert): string
    {
        $payload = json_encode($alert, JSON_THROW_ON_ERROR);
        if (strlen($payload) > 8192) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/alert', 'reason' => 'payload_too_large']]);
        }

        return DB::transaction(function () use ($deliveryId, $sourceId, $recipientId, $tenantKey, $alert, $payload): string {
            DB::table('msg_realtime_publish_intents')->insertOrIgnore([
                'delivery_intent_id' => $deliveryId,
                'source_event_id' => $sourceId,
                'recipient_id' => $recipientId,
                'tenant_key' => $tenantKey,
                'channel_name' => 'private-edufy.alerts.'.$tenantKey.'.'.$recipientId,
                'payload' => $payload,
                'next_attempt_at' => now(),
            ]);

            $byDelivery = DB::table('msg_realtime_publish_intents')->where('delivery_intent_id', $deliveryId)->get();
            $bySource = DB::table('msg_realtime_publish_intents')->where('source_event_id', $sourceId)->where('recipient_id', $recipientId)->get();
            $rows = $byDelivery->concat($bySource)->unique('delivery_intent_id')->values();
            $row = $rows->first();
            $stored = $row === null ? [] : json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            if ($rows->count() !== 1 || $row->source_event_id !== $sourceId || $row->recipient_id !== $recipientId
                || $row->tenant_key !== $tenantKey || $stored['event_name'] !== $alert['event_name'] || $stored['entity_ref'] !== $alert['entity_ref']) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }

            return $row->delivery_intent_id;
        });
    }
}
