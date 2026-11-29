<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

use DateTimeImmutable;
use JsonSerializable;

/** Подписчик получает только уже очищенный снимок конверта, без Eloquent и объекта эмитента. */
final readonly class EventEnvelopeData implements JsonSerializable
{
    /**
     * @param  array{type: string, id: ?string}  $actor
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $eventId,
        public string $name,
        public int $schemaVersion,
        public DateTimeImmutable $occurredAt,
        public ?string $schoolId,
        public array $actor,
        public array $payload,
        public ?string $traceparent = null,
    ) {}

    /** @return array{eventId: string, name: string, schemaVersion: int, occurredAt: string, schoolId: ?string, actor: array{type: string, id: ?string}, payload: array<string, mixed>, traceparent?: string} */
    public function jsonSerialize(): array
    {
        return [
            'eventId' => $this->eventId, 'name' => $this->name, 'schemaVersion' => $this->schemaVersion,
            'occurredAt' => $this->occurredAt->format('Y-m-d\TH:i:s.uP'), 'schoolId' => $this->schoolId,
            'actor' => $this->actor, 'payload' => $this->payload,
            ...($this->traceparent === null ? [] : ['traceparent' => $this->traceparent]),
        ];
    }
}
