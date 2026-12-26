<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use JsonSerializable;
use LogicException;

/** Паттерн CoreX Events/DomainEvent и SettingChanged, адаптация D202/D203: без зависимости от CoreX. */
abstract class DomainEvent implements JsonSerializable
{
    public readonly string $eventId;

    public readonly DateTimeImmutable $occurredAt;

    public readonly ?string $schoolId;

    public readonly int $schemaVersion;

    /** @var array{type: string, id: ?string} */
    public readonly array $actor;

    /** @var array<string, mixed> */
    private readonly array $body;

    /** Registry scope resolved once at construction: platform events carry no school_id. */
    public readonly bool $platformScoped;

    /**
     * @param  array<mixed, mixed>  $actor
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        TenantContext $tenant,
        EventRegistry $registry,
        array $payload,
        array $actor = ['type' => 'system', 'id' => null],
        ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->eventId = $eventId ?? self::uuid7();
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable;
        $this->schemaVersion = static::version();
        // Only an event the registry declares platform-scoped carries no school_id; every other event keeps the
        // tenant's stored school_id (a non-school, non-platform tenant still fails in storedId()).
        $definition = $registry->definition(name: static::name(), version: $this->schemaVersion);
        $this->platformScoped = ($definition['scope'] ?? 'school') === 'platform';
        $this->schoolId = $this->platformScoped
            ? null : $tenant->key()->storedId();

        $actor = self::normalizeActor($actor);
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $this->eventId)
            || $this->schemaVersion < 1
            || (($actor['type'] === 'system') !== ($actor['id'] === null))
            || ($actor['id'] !== null && ! self::isUuid($actor['id']))) {
            throw new LogicException('Некорректный конверт доменного события.');
        }

        $this->actor = $actor;
        foreach ($definition['payload_fields'] as $field) {
            if (($field['sensitive'] ?? false) && array_key_exists($field['name'], $payload)) {
                $payload[$field['name']] = '••••••';
            }
        }
        $this->body = $payload;
        $registry->validate($this);
    }

    abstract public static function name(): string;

    public static function version(): int
    {
        return 1;
    }

    /** @return array{eventId: string, name: string, schemaVersion: int, occurredAt: string, schoolId: ?string, actor: array{type: string, id: ?string}, payload: array<string, mixed>} */
    final public function jsonSerialize(): array
    {
        return [
            'eventId' => $this->eventId, 'name' => static::name(), 'schemaVersion' => $this->schemaVersion,
            'occurredAt' => $this->occurredAt->format('Y-m-d\TH:i:s.uP'), 'schoolId' => $this->schoolId,
            'actor' => $this->actor, 'payload' => $this->body,
        ];
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * @param  array<mixed, mixed>  $actor
     * @return array{type: string, id: ?string}
     */
    private static function normalizeActor(array $actor): array
    {
        if (array_keys($actor) !== ['type', 'id']) {
            throw new LogicException('Некорректная структура актора доменного события.');
        }
        $type = $actor['type'];
        $id = $actor['id'];
        $actorType = $type instanceof EventActorType ? $type : (is_string($type) ? EventActorType::tryFrom($type) : null);
        if ($actorType === null || ($id !== null && ! is_string($id))) {
            throw new LogicException('Некорректные типы актора доменного события.');
        }

        return ['type' => $actorType->value, 'id' => $id];
    }

    private static function uuid7(): string
    {
        $hex = str_pad(dechex((int) floor(microtime(true) * 1000)), 12, '0', STR_PAD_LEFT).bin2hex(random_bytes(10));
        $hex[12] = '7';
        $hex[16] = dechex((hexdec($hex[16]) & 3) | 8);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }
}
