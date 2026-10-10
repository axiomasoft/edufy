<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * B1.1 envelope codec: the in-process snapshot (EventEnvelopeData) <-> the E1 wire envelope of
 * contracts/_shared/event.schema.json (event_id, name, version, producer, occurred_at, correlation_id, causation_id,
 * scope, aggregate_id, revision, payload). The event schema (contracts/<producer>/events/<name>/v<N>.schema.json) is
 * independent of any handler class. Pure data; no transport, no business rules.
 */
final class EventEnvelopeCodec
{
    public const PURPOSE = 'event.delivery';

    /** @return array{event_id: string, name: string, version: int, producer: string, occurred_at: string, correlation_id: ?string, causation_id: ?string, scope: array{type: string, owner: string, id: ?string, purpose: string}, aggregate_id: ?string, revision: ?int, payload: array<string, mixed>} */
    public static function encode(EventEnvelopeData $event, string $producer, ?string $correlationId = null, ?string $causationId = null): array
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $producer) !== 1) {
            throw new InvalidArgumentException("Invalid producer '{$producer}'.");
        }

        return [
            'event_id' => $event->eventId,
            'name' => $event->name,
            'version' => $event->schemaVersion,
            'producer' => $producer,
            'occurred_at' => $event->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'correlation_id' => $correlationId,
            'causation_id' => $causationId,
            'scope' => $event->schoolId === null
                ? ['type' => 'platform', 'owner' => $producer, 'id' => null, 'purpose' => self::PURPOSE]
                : ['type' => 'school', 'owner' => $producer, 'id' => $event->schoolId, 'purpose' => self::PURPOSE],
            'aggregate_id' => null,
            'revision' => null,
            'payload' => $event->payload,
        ];
    }

    /**
     * The consumer side (B5.1): an E1 envelope back to the in-process snapshot. The actor is not part of E1 (it stays
     * in the producer's audit), so a received event is always attributed to the system.
     *
     * @param  array<string, mixed>  $envelope
     */
    public static function decode(array $envelope): EventEnvelopeData
    {
        foreach (['event_id', 'name', 'version', 'occurred_at', 'scope', 'payload'] as $key) {
            if (! array_key_exists($key, $envelope)) {
                throw new InvalidArgumentException("E1 envelope without {$key}.");
            }
        }
        $scope = $envelope['scope'];
        if (! is_array($scope) || ! is_array($envelope['payload']) || ! is_int($envelope['version']) || ! is_string($envelope['event_id'])
            || ! is_string($envelope['name']) || ! is_string($envelope['occurred_at'])) {
            throw new InvalidArgumentException('Malformed E1 envelope.');
        }
        $school = ($scope['type'] ?? null) === 'school' ? $scope['id'] ?? null : null;

        /** @var array<string, mixed> $payload */
        $payload = $envelope['payload'];

        return new EventEnvelopeData(eventId: $envelope['event_id'], name: $envelope['name'], schemaVersion: $envelope['version'],
            occurredAt: new DateTimeImmutable($envelope['occurred_at']), schoolId: is_string($school) ? $school : null,
            actor: ['type' => 'system', 'id' => null], payload: $payload);
    }
}
