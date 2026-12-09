<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Community;

interface RealtimeAlertPort
{
    /** @param array{event_name: string, entity_ref: string} $alert */
    public function publish(string $deliveryId, string $sourceId, string $recipientId, string $tenantKey, array $alert): void;
}
