<?php

declare(strict_types=1);

namespace Platform\Application\Events;

use Illuminate\Contracts\Container\Container;
use LogicException;
use Platform\Contracts\Cancellable;
use Platform\Contracts\DomainEvent;
use Platform\Contracts\EventRegistry;

/**
 * Компилятор объявлений Modules/<Owner>/resources/events-registry.json.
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

    /**
     * @param  array<string, RegistryDocument>  $documents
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
        foreach ($documents as $module => $document) {
            foreach ($document['handlers'] ?? [] as $key => $handler) { // @phpstan-ignore nullCoalesce.offset (Проверяем входящий JSON.)
                if (! preg_match('/^'.preg_quote($shorts[$module] ?? '', '/').'\.[a-z][a-z0-9_]*$/', $key)
                    || isset($handlers[$key]) || ! is_string($handler)) { // @phpstan-ignore function.alreadyNarrowedType (Проверяем входящий JSON.)
                    throw new LogicException('Некорректный ключ или коллизия подписчика.');
                }
                $handlers[$key] = $handler;
            }
            foreach ($document['events'] ?? [] as $entry) { // @phpstan-ignore nullCoalesce.offset (Проверяем входящий JSON.)
                foreach (['name', 'schema_version', 'owner_module', 'class', 'payload_fields', 'emitters', 'subscribers', 'cancellable', 'status', 'deprecated_since', 'replaced_by'] as $field) {
                    if (! array_key_exists($field, $entry)) {
                        throw new LogicException('Неполная запись реестра событий.');
                    }
                }
                $key = $entry['name'].':'.$entry['schema_version'];
                if (isset($events[$key]) || $entry['owner_module'] !== $module
                    || ! isset($shorts[$module])
                    || ! preg_match('/^'.preg_quote($shorts[$module], '/').'\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $entry['name'])
                    || strlen($entry['name']) > 80 || ! is_int($entry['schema_version']) || $entry['schema_version'] < 1 // @phpstan-ignore function.alreadyNarrowedType (Проверяем входящий JSON.)
                    || ! in_array($entry['status'], ['active', 'deprecated', 'removed'], true) // @phpstan-ignore function.alreadyNarrowedType (Проверяем входящий JSON.)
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
                        || ! in_array($field['type'], ['uuid', 'enum', 'integer', 'number', 'boolean', 'date', 'datetime'], true) // @phpstan-ignore function.alreadyNarrowedType (Проверяем входящий JSON.)
                        || ($field['type'] === 'enum' && empty($field['values']))
                        || (preg_match('/email|phone|full_name|text|content/i', $field['name']) && empty($field['pii_exception']))) {
                        throw new LogicException('Некорректная схема payload или поле ПДн без обоснования.');
                    }
                    $fields[$field['name']] = $field;
                }
                $events[$key] = $entry;
            }
        }
        foreach ($events as $entry) {
            foreach ($entry['subscribers'] as $key) {
                if (! isset($handlers[$key])) {
                    throw new LogicException('Подписчик не имеет обработчика.');
                }
            }
        }
        self::validateHistory(events: array_values($events), previous: $previous, phases: array_map(static fn (array $document): mixed => $document['phase'] ?? null, $documents));
        $this->events = $events;
        $this->handlers = $handlers;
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
        return array_values($this->events);
    }

    public function definition(string $name, int $version): array
    {
        return $this->events[$name.':'.$version] ?? throw new LogicException('Событие/версия отсутствует в реестре.');
    }

    public function subscriber(string $consumerKey): callable
    {
        $class = $this->handlers[$consumerKey] ?? throw new LogicException('Неизвестный подписчик.');

        $handler = [$this->container->make($class), 'handle'];
        if (! is_callable($handler)) {
            throw new LogicException('Обработчик не реализует handle.');
        }

        return $handler;
    }

    public function validate(DomainEvent $event): array
    {
        $entry = $this->definition(name: $event::name(), version: $event->schemaVersion);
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
                'datetime' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value),
            };
            if (! $valid) {
                throw new LogicException('Payload нарушает объявленную схему.');
            }
        }

        return $payload;
    }
}
