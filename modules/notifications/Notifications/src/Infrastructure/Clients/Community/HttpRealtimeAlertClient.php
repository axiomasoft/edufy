<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\Community;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use LogicException;
use Notifications\Application\Ports\Community\RealtimeAlertPort;

final readonly class HttpRealtimeAlertClient implements RealtimeAlertPort
{
    /** @param Closure(): WireClient $client */
    public function __construct(private Closure $client) {}

    public function publish(string $deliveryId, string $sourceId, string $recipientId, string $tenantKey, array $alert): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Realtime delivery requires a committed intent.');
        }

        [$type, $id] = explode(':', $tenantKey, 2);
        $reply = ($this->client)()->call('community.realtime.publish_alert', [
            'delivery_intent_id' => $deliveryId,
            'source_event_id' => $sourceId,
            'recipient_id' => $recipientId,
            'tenant_key' => $tenantKey,
            'alert' => $alert,
        ], new CallContext(
            operationId: $deliveryId,
            correlationId: $deliveryId,
            scope: ['type' => $type, 'owner' => 'community', 'id' => $type === 'school' ? $id : null, 'purpose' => 'realtime.publish_alert'],
        ));

        if (! $reply->ok() || $reply->pending() || ($reply->data['result']['delivery_intent_id'] ?? null) !== $deliveryId) {
            throw new CapabilityUnavailable('community.realtime.publish_alert', 'community', 'publish_ack_unavailable');
        }
    }
}
