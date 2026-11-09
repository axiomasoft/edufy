<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Events\NotDurable;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Owned event definitions and explicitly imported envelope metadata. Foreign producer classes are never loaded.
 * A subscriber key with no local handler is a remote recipient: it is not loaded as a class.
 *
 * @phpstan-import-type EventEntry from EventRegistry
 */
final readonly class LocalEventRegistry implements EventRegistry
{
    /** @var array<string, EventEntry> */
    private array $events;

    /** @var array<string, class-string> */
    private array $handlers;

    /** @var array<string, true> */
    private array $imports;

    /**
     * @param  array<string, array<mixed, mixed>>  $documents
     * @param  list<array<string, mixed>>  $imports  Consumer envelope metadata, never a local publishing capability.
     */
    public function __construct(private Container $container, array $documents, array $imports = [])
    {
        $events = [];
        $handlers = [];
        foreach ($documents as $module => $document) {
            if (! is_string($module) || ! is_array($document)) {
                throw new LogicException('Некорректная структура реестра событий.');
            }
            foreach ($document['handlers'] ?? [] as $key => $handler) {
                if (! is_string($key) || ! is_string($handler) || ! class_exists($handler)) {
                    throw new LogicException('Обработчик события должен ссылаться на существующий класс.');
                }
                $handlers[$key] = $handler;
            }
            foreach ($document['events'] ?? [] as $entry) {
                if (! is_array($entry)) {
                    throw new LogicException('Запись реестра событий должна быть объектом.');
                }
                $normalized = $this->normalize($entry, $module);
                $events[$normalized['name'].':'.$normalized['schema_version']] = $normalized;
            }
        }
        $imported = [];
        foreach ($imports as $entry) {
            $module = $entry['owner_module'] ?? null;
            if (! is_string($module) || ($entry['emitters'] ?? []) !== []) {
                throw new LogicException('Импорт события не предоставляет право публикации.');
            }
            $normalized = $this->normalize($entry, $module, imported: true);
            $key = $normalized['name'].':'.$normalized['schema_version'];
            if (isset($events[$key])) {
                throw new LogicException('Импорт события конфликтует с локальным реестром.');
            }
            $events[$key] = $normalized;
            $imported[$key] = true;
        }
        $this->events = $events;
        $this->handlers = $handlers;
        $this->imports = $imported;
    }

    public function all(): array
    {
        return array_values($this->events);
    }

    public function definition(string $name, int $version): array
    {
        return $this->events[$name.':'.$version] ?? throw new LogicException('Событие/версия отсутствует в реестре.');
    }

    public function subscriber(string $consumerKey): callable
    {
        $class = $this->handlers[$consumerKey] ?? null;
        if ($class === null) {
            throw new CapabilityUnavailable('runtime.events.register', 'runtime', 'remote recipient has no local handler');
        }
        $handler = [$this->container->make($class), 'handle'];
        if (! is_callable($handler)) {
            throw new LogicException('Обработчик не реализует handle.');
        }

        return $handler;
    }

    public function validate(DomainEvent $event): array
    {
        $entry = $this->definition($event::name(), $event->schemaVersion);
        if (isset($this->imports[$event::name().':'.$event->schemaVersion])
            || $entry['status'] === 'removed' || $entry['class'] !== $event::class || ($event instanceof NotDurable) !== $entry['cancellable']) {
            throw new LogicException('Публикация удалённого события или неверного класса запрещена.');
        }
        $payload = $event->jsonSerialize()['payload'];
        $fields = array_column($entry['payload_fields'], null, 'name');
        if (array_diff(array_keys($payload), array_keys($fields)) !== []) {
            throw new LogicException('Payload содержит необъявленные поля.');
        }
        foreach ($fields as $name => $field) {
            if (! array_key_exists($name, $payload)) {
                if ($field['required'] ?? true) {
                    throw new LogicException('Payload не содержит обязательного поля.');
                }

                continue;
            }
            if ($field['sensitive'] ?? false) {
                $payload[$name] = '••••••';

                continue;
            }
            $value = $payload[$name];
            if ($value === null && ($field['nullable'] ?? false) === true) {
                continue;
            }
            $valid = match ($field['type']) {
                'uuid' => is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1,
                'uuid_list' => is_array($value) && array_is_list($value) && count($value) >= 1 && count($value) <= 100
                    && count(array_unique($value, SORT_REGULAR)) === count($value)
                    && array_all($value, static fn (mixed $id): bool => is_string($id)
                        && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id) === 1),
                'string_list' => is_array($value) && array_is_list($value) && count($value) >= 1 && count($value) <= 100
                    && count(array_unique($value, SORT_REGULAR)) === count($value)
                    && array_all($value, static fn (mixed $item): bool => is_string($item) && preg_match('/^[a-z][a-z0-9_.]{0,79}$/', $item) === 1),
                'enum' => is_string($value) && in_array($value, $field['values'] ?? [], true),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1,
                'datetime' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value) === 1,
                default => false,
            };
            if (! $valid) {
                throw new LogicException('Payload нарушает объявленную схему.');
            }
        }

        return $payload;
    }

    /**
     * @param  array<mixed, mixed>  $entry
     * @return EventEntry
     */
    private function normalize(array $entry, string $module, bool $imported = false): array
    {
        $name = $entry['name'] ?? null;
        $class = $entry['class'] ?? null;
        $version = $entry['schema_version'] ?? null;
        $subscribers = $entry['subscribers'] ?? [];
        $fields = $entry['payload_fields'] ?? [];
        if (! is_string($name) || ! is_string($class) || ! is_int($version) || ! is_array($subscribers) || ! is_array($fields)) {
            throw new LogicException('Некорректные типы записи реестра событий.');
        }
        if (! $imported && (! is_subclass_of($class, DomainEvent::class) || $class::name() !== $name || $class::version() !== $version)) {
            throw new LogicException('Запись реестра не совпадает с классом события.');
        }
        if (($entry['owner_module'] ?? null) !== $module) {
            throw new LogicException('Событие объявлено не своим модулем.');
        }

        return [
            'name' => $name,
            'schema_version' => $version,
            'owner_module' => $module,
            'class' => $class,
            'payload_fields' => array_values(array_filter($fields, 'is_array')),
            'emitters' => is_array($entry['emitters'] ?? null) ? array_values($entry['emitters']) : [],
            'subscribers' => array_values(array_filter($subscribers, 'is_string')),
            'cancellable' => ($entry['cancellable'] ?? false) === true,
            'status' => is_string($entry['status'] ?? null) ? $entry['status'] : 'active',
            'deprecated_since' => is_string($entry['deprecated_since'] ?? null) ? $entry['deprecated_since'] : null,
            'replaced_by' => is_string($entry['replaced_by'] ?? null) ? $entry['replaced_by'] : null,
            'scope' => in_array($entry['scope'] ?? 'school', ['school', 'platform'], true) ? ($entry['scope'] ?? 'school')
                : throw new LogicException('Некорректный scope события.'),
        ];
    }
}
