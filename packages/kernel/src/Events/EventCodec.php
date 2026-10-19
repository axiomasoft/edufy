<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

/** E1 envelope (contracts/_shared/event.schema.json). Handler class names are not part of the envelope. */
final class EventCodec
{
    /** @return array{event_id: string, name: string, version: int, producer: string, occurred_at: string, correlation_id: null, causation_id: null, scope: array{type: string, owner: string, id: ?string, purpose: string}, aggregate_id: null, revision: null, payload: array<string, mixed>} */
    public static function envelope(DomainEvent $event): array
    {
        $serialized = $event->jsonSerialize();
        $name = $event::name();
        $producer = explode('.', $name, 2)[0];

        return [
            'event_id' => $event->eventId,
            'name' => $name,
            'version' => $event->schemaVersion,
            'producer' => $producer,
            'occurred_at' => $serialized['occurredAt'],
            'correlation_id' => null,
            'causation_id' => null,
            'scope' => [
                'type' => $event->schoolId === null ? 'service' : 'school',
                'owner' => $producer,
                'id' => $event->schoolId,
                'purpose' => $name,
            ],
            'aggregate_id' => null,
            'revision' => null,
            'payload' => $serialized['payload'],
        ];
    }
}
