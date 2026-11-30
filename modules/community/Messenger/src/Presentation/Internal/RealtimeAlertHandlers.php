<?php

declare(strict_types=1);

namespace Messenger\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Messenger\Application\Realtime\PublishRealtimeAlert;

final readonly class RealtimeAlertHandlers
{
    public function __construct(private PublishRealtimeAlert $alerts) {}

    public function publish(OperationRequest $request): HandlerResult
    {
        $payload = $request->payload;
        $tenant = RealtimeChannelAuthHandlers::tenant($request);
        if ($payload['tenant_key'] !== $tenant->type.':'.($tenant->id ?? 'installation')) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($payload['delivery_intent_id'] !== $request->operationId) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/delivery_intent_id', 'reason' => 'operation_id_mismatch']]);
        }

        $accepted = $this->alerts->persist(
            $payload['delivery_intent_id'], $payload['source_event_id'], $payload['recipient_id'], $payload['tenant_key'], $payload['alert'],
        );

        return new HandlerResult(['result' => ['delivery_intent_id' => $accepted]]);
    }
}
