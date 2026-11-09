<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

/**
 * @phpstan-type PayloadField array{name: string, type: 'uuid'|'uuid_list'|'string_list'|'enum'|'integer'|'number'|'boolean'|'date'|'datetime', values?: list<string>, required?: bool, nullable?: bool, sensitive?: bool, pii_exception?: string}
 * @phpstan-type EventEntry array{name: string, schema_version: int, owner_module: string, class: class-string<DomainEvent>, payload_fields: list<PayloadField>, emitters: list<string>, subscribers: list<string>, cancellable: bool, status: 'active'|'deprecated'|'removed', deprecated_since: ?string, replaced_by: ?string, scope?: 'school'|'platform'}
 * @phpstan-type RegistryDocument array{phase?: string, events: list<EventEntry>, handlers: array<string, class-string>}
 */
interface EventRegistry
{
    /** @return list<EventEntry> */
    public function all(): array;

    /** @return EventEntry */
    public function definition(string $name, int $version): array;

    /** @return array<string, mixed> */
    public function validate(DomainEvent $event): array;

    /** @return callable(EventEnvelopeData): void Ключ стабилен при переименовании класса слушателя. */
    public function subscriber(string $consumerKey): callable;
}
