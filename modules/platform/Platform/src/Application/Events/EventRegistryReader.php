<?php

declare(strict_types=1);

namespace Platform\Application\Events;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Outbox\LocalEventRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Platform\Contracts\Cancellable;

/**
 * Компилятор объявлений modules/<service>/<Owner>/resources/events-registry.json.
 *
 * @phpstan-import-type EventEntry from EventRegistry
 * @phpstan-import-type RegistryDocument from EventRegistry
 */
final readonly class EventRegistryReader implements EventRegistry
{
    /** @var array<string, EventEntry> */
    private array $events;

    /** @var array<string, class-string> */
    private array $handlers;

    private LocalEventRegistry $imports;

    /**
     * @param  array<string, array<mixed, mixed>>  $documents
     * @param  list<array{name: string, module_short: string}>  $modules
     * @param  list<EventEntry>  $previous
     */
    public function __construct(private Container $container, array $documents, array $modules, array $previous = [])
    {
        $shorts = array_column($modules, 'module_short', 'name');
        if (count(array_unique($shorts)) !== count($shorts)) {
            throw new LogicException('Коллизия module_short.');
        }
        $events = [];
        $handlers = [];
        $imports = [];
        $normalizedDocuments = [];
        foreach ($documents as $module => $document) {
            $declarations = $document['imports'] ?? [];
            if (! is_array($declarations) || ! array_is_list($declarations)) {
                throw new LogicException('Expected a list of imported events.');
            }
            foreach ($declarations as $import) {
                if (! is_array($import) || ! is_string($import['owner_module'] ?? null) || isset($shorts[$import['owner_module']])) {
                    throw new LogicException('Imported events require a foreign owner.');
                }
                $imports[] = $import;
            }
            $document = self::normalizeDocument($document);
            $normalizedDocuments[$module] = $document;
            foreach ($document['handlers'] as $key => $handler) {
                if (! preg_match('/^'.preg_quote($shorts[$module] ?? '', '/').'(?:\.[a-z][a-z0-9_]*)+$/D', $key)
                    || isset($handlers[$key])) {
                    throw new LogicException('Некорректный ключ или коллизия подписчика.');
                }
                $handlers[$key] = $handler;
            }
            foreach ($document['events'] as $entry) {
                $key = $entry['name'].':'.$entry['schema_version'];
                if (isset($events[$key]) || $entry['owner_module'] !== $module
                    || ! isset($shorts[$module])
                    || ! preg_match('/^'.preg_quote($shorts[$module], '/').'\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $entry['name'])
                    || strlen($entry['name']) > 80 || $entry['schema_version'] < 1
                    || ! is_subclass_of($entry['class'], DomainEvent::class)
                    || $entry['name'] !== $entry['class']::name()
                    || $entry['schema_version'] !== $entry['class']::version()
                    || (is_subclass_of($entry['class'], Cancellable::class) !== $entry['cancellable'])
                    || count(array_unique($entry['subscribers'])) !== count($entry['subscribers'])
                    || ($entry['status'] === 'removed' && $entry['subscribers'] !== [])) {
                    throw new LogicException('Некорректная запись или коллизия события.');
                }
                if ($entry['status'] === 'deprecated' && (! $entry['deprecated_since'] || ! $entry['replaced_by'])) {
                    throw new LogicException('Депрекация требует волны и замены.');
                }
                $fields = [];
                foreach ($entry['payload_fields'] as $field) {
                    if (isset($fields[$field['name']])
                        || ($field['type'] === 'enum' && empty($field['values']))
                        || (preg_match('/email|phone|full_name|text|content/i', $field['name']) && empty($field['pii_exception']))) {
                        throw new LogicException('Некорректная схема payload или поле ПДн без обоснования.');
                    }
                    $fields[$field['name']] = $field;
                }
                $events[$key] = $entry;
            }
        }
        $this->imports = new LocalEventRegistry($container, [], $imports);
        foreach ($this->imports->all() as $entry) {
            if (isset($events[$entry['name'].':'.$entry['schema_version']])
                || array_diff($entry['subscribers'], array_keys($handlers)) !== []) {
                throw new LogicException('Imported event conflicts with an owned event or has no local handler.');
            }
        }
        foreach ($events as $entry) {
            foreach ($entry['subscribers'] as $key) {
                if (! preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $key)) {
                    throw new LogicException('Некорректный ключ подписчика.');
                }
                // Foreign service recipients are routing keys. Only this app's modules own PHP handlers.
                if (! isset($handlers[$key]) && in_array(explode('.', $key, 2)[0], $shorts, true)) {
                    throw new LogicException('Подписчик не имеет обработчика.');
                }
            }
        }
        self::validateHistory(events: array_values($events), previous: $previous, phases: array_map(static fn (array $document): string => $document['phase'] ?? '', $normalizedDocuments));
        $this->events = $events;
        $this->handlers = $handlers;
    }

    /**
     * @param  array<mixed, mixed>  $document
     * @return RegistryDocument
     */
    private static function normalizeDocument(array $document): array
    {
        $phase = $document['phase'] ?? '';
        $events = $document['events'] ?? [];
        $handlers = $document['handlers'] ?? [];
        if (! is_string($phase) || ! is_array($events) || ! array_is_list($events) || ! is_array($handlers)) {
            throw new LogicException('Некорректная структура реестра событий.');
        }

        $normalizedEvents = [];
        foreach ($events as $entry) {
            if (! is_array($entry)) {
                throw new LogicException('Запись реестра событий должна быть объектом.');
            }
            $normalizedEvents[] = self::normalizeEvent($entry);
        }

        $normalizedHandlers = [];
        foreach ($handlers as $key => $handler) {
            if (! is_string($key) || ! is_string($handler) || ! class_exists($handler)) {
                throw new LogicException('Обработчик события должен ссылаться на существующий класс.');
            }
            $normalizedHandlers[$key] = $handler;
        }

        return ['phase' => $phase, 'events' => $normalizedEvents, 'handlers' => $normalizedHandlers];
    }

    /**
     * @param  array<mixed, mixed>  $entry
     * @return EventEntry
     */
    private static function normalizeEvent(array $entry): array
    {
        $name = self::requiredString($entry, 'name');
        $ownerModule = self::requiredString($entry, 'owner_module');
        $class = self::requiredString($entry, 'class');
        $schemaVersion = $entry['schema_version'] ?? null;
        $cancellable = $entry['cancellable'] ?? null;
        $status = $entry['status'] ?? null;
        $deprecatedSince = self::nullableString($entry, 'deprecated_since');
        $replacedBy = self::nullableString($entry, 'replaced_by');
        $payloadFields = $entry['payload_fields'] ?? null;
        $emitters = $entry['emitters'] ?? null;
        $subscribers = $entry['subscribers'] ?? null;
        $scope = $entry['scope'] ?? 'school';

        if (! is_int($schemaVersion) || ! is_bool($cancellable)
            || ! is_string($status) || ! in_array($status, ['active', 'deprecated', 'removed'], true)
            || ! is_subclass_of($class, DomainEvent::class)
            || ! is_array($payloadFields) || ! array_is_list($payloadFields)
            || ! is_array($emitters) || ! is_array($subscribers) || ! in_array($scope, ['school', 'platform'], true)) {
            throw new LogicException('Некорректные типы записи реестра событий.');
        }

        $normalizedFields = [];
        foreach ($payloadFields as $field) {
            if (! is_array($field)) {
                throw new LogicException('Поле payload должно быть объектом.');
            }
            $normalizedFields[] = self::normalizePayloadField($field);
        }

        return [
            'name' => $name,
            'schema_version' => $schemaVersion,
            'owner_module' => $ownerModule,
            'class' => $class,
            'payload_fields' => $normalizedFields,
            'emitters' => self::stringList($emitters),
            'subscribers' => self::stringList($subscribers),
            'cancellable' => $cancellable,
            'status' => $status,
            'deprecated_since' => $deprecatedSince,
            'replaced_by' => $replacedBy,
            'scope' => $scope,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $field
     * @return array{name: string, type: 'uuid'|'enum'|'integer'|'number'|'boolean'|'date'|'datetime', values: list<string>, required: bool, sensitive: bool, pii_exception: string}
     */
    private static function normalizePayloadField(array $field): array
    {
        $name = self::requiredString($field, 'name');
        $type = self::requiredString($field, 'type');
        $values = $field['values'] ?? [];
        $required = $field['required'] ?? true;
        $sensitive = $field['sensitive'] ?? false;
        $piiException = $field['pii_exception'] ?? '';
        if (! in_array($type, ['uuid', 'uuid_list', 'string_list', 'enum', 'integer', 'number', 'boolean', 'date', 'datetime'], true)
            || ! is_array($values) || ! is_bool($required) || ! is_bool($sensitive) || ! is_string($piiException)) {
            throw new LogicException('Некорректные типы поля payload.');
        }

        return [
            'name' => $name,
            'type' => $type,
            'values' => self::stringList($values),
            'required' => $required,
            'sensitive' => $sensitive,
            'pii_exception' => $piiException,
        ];
    }

    /** @param array<mixed, mixed> $values */
    private static function requiredString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new LogicException("Поле {$key} должно быть непустой строкой.");
        }

        return $value;
    }

    /** @param array<mixed, mixed> $values */
    private static function nullableString(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new LogicException("Поле {$key} должно быть строкой или null.");
        }

        return $value;
    }

    /**
     * @param  array<mixed, mixed>  $values
     * @return list<string>
     */
    private static function stringList(array $values): array
    {
        if (! array_is_list($values)) {
            throw new LogicException('Ожидался JSON-список строк.');
        }
        $strings = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new LogicException('Ожидался JSON-список строк.');
            }
            $strings[] = $value;
        }

        return $strings;
    }

    /**
     * Сравнение деклараций без загрузки исторических PHP-классов.
     *
     * @param  list<EventEntry>  $events
     * @param  list<EventEntry>  $previous
     * @param  array<string, mixed>  $phases
     */
    public static function validateHistory(array $events, array $previous, array $phases): void
    {
        $events = array_combine(array_map(static fn (array $entry): string => $entry['name'].':'.$entry['schema_version'], $events), $events);
        // Исторический baseline поступает из Git в архитектурную проверку: runtime не требует .git.
        foreach ($previous as $old) {
            $new = $events[$old['name'].':'.$old['schema_version']] ?? null;
            $phase = $phases[$old['owner_module']] ?? null;
            $windowElapsed = is_string($phase) && preg_match('/^P(\d+)$/', $phase, $currentPhase)
                && preg_match('/^P(\d+)$/', $old['deprecated_since'] ?? '', $deprecatedPhase)
                && (int) $currentPhase[1] > (int) $deprecatedPhase[1];
            if ($new === null
                || ($old['status'] === 'deprecated' && array_diff($new['subscribers'], $old['subscribers']))
                || ($old['status'] === 'active' && $new['status'] === 'removed')
                || ($old['status'] === 'deprecated' && $new['status'] === 'removed' && ! $windowElapsed)
                || ($old['status'] !== 'active' && $new['status'] === 'active')
                || ($old['status'] === 'removed' && $new['status'] !== 'removed')) {
                throw new LogicException('Нарушено окно deprecate → alias → remove.');
            }
        }
    }

    public function all(): array
    {
        return [...array_values($this->events), ...$this->imports->all()];
    }

    public function definition(string $name, int $version): array
    {
        return $this->events[$name.':'.$version] ?? $this->imports->definition($name, $version);
    }

    public function subscriber(string $consumerKey): callable
    {
        $class = $this->handlers[$consumerKey]
            ?? throw new CapabilityUnavailable('runtime.events.register', 'runtime', 'remote recipient has no local handler');

        $handler = [$this->container->make($class), 'handle'];
        if (! is_callable($handler)) {
            throw new LogicException('Обработчик не реализует handle.');
        }

        return $handler;
    }

    public function validate(DomainEvent $event): array
    {
        $entry = $this->events[$event::name().':'.$event->schemaVersion]
            ?? throw new LogicException('Публиковать можно только собственные события модуля.');
        if ($entry['status'] === 'removed' || $entry['class'] !== $event::class) {
            throw new LogicException('Публикация удалённого события или неверного класса запрещена.');
        }
        $payload = $event->jsonSerialize()['payload'];
        $fields = array_column($entry['payload_fields'], null, 'name');
        // Необязательные расширения объявляет эмитент; подписчик читает лишь известные ему поля.
        if (array_diff(array_keys($payload), array_keys($fields))) {
            throw new LogicException('Payload содержит необъявленные поля.');
        }
        foreach ($fields as $name => $field) {
            if (! array_key_exists($name, $payload)) {
                if ($field['required'] ?? true) {
                    throw new LogicException('Payload не содержит обязательного поля.');
                }

                continue;
            }
            $value = $payload[$name];
            if ($field['sensitive'] ?? false) {
                $payload[$name] = '••••••';

                continue;
            }
            $valid = match ($field['type']) {
                'uuid' => is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value),
                'enum' => is_string($value) && in_array($value, $field['values'] ?? [], true),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value),
                'uuid_list' => is_array($value) && array_is_list($value) && $value !== [] && array_all($value, static fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id) === 1),
                'string_list' => is_array($value) && array_is_list($value) && $value !== [] && count($value) <= 100 && count(array_unique($value, SORT_REGULAR)) === count($value)
                    && array_all($value, static fn (mixed $item): bool => is_string($item) && preg_match('/^[a-z][a-z0-9_.]{0,79}$/', $item) === 1),
                'datetime' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value),
            };
            if (! $valid) {
                throw new LogicException('Payload нарушает объявленную схему.');
            }
        }

        return $payload;
    }
}
