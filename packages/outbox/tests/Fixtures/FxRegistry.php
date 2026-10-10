<?php

declare(strict_types=1);

namespace Edufy\Outbox\Tests\Fixtures;

use Edufy\Outbox\LocalEventRegistry;
use Illuminate\Contracts\Container\Container;

/** Registry document of the fixture module Fixture (module_short fx): one local and one remote subscriber. */
final class FxRegistry
{
    public const REMOTE = 'notify.route_event';

    /** @param list<string> $subscribers */
    public static function make(Container $container, array $subscribers = ['fx.local_probe', self::REMOTE], ?array $handlers = null): LocalEventRegistry
    {
        return new LocalEventRegistry(container: $container, documents: ['Fixture' => self::document($subscribers, $handlers)],
            modules: [['name' => 'Fixture', 'module_short' => 'fx']]);
    }

    /**
     * @param  list<string>  $subscribers
     * @param  array<string, class-string>|null  $handlers
     * @return array<string, mixed>
     */
    public static function document(array $subscribers, ?array $handlers = null): array
    {
        $entry = static fn (string $name, string $class, bool $cancellable, array $subs): array => [
            'name' => $name, 'schema_version' => 1, 'owner_module' => 'Fixture', 'class' => $class,
            'payload_fields' => [['name' => 'thing_id', 'type' => 'uuid', 'required' => true], ['name' => 'count', 'type' => 'integer', 'required' => false]],
            'emitters' => ['Fixture'], 'subscribers' => $subs, 'cancellable' => $cancellable, 'status' => 'active',
            'deprecated_since' => null, 'replaced_by' => null,
        ];

        return ['phase' => 'P2', 'events' => [
            $entry('fx.thing.happened', FxThingHappened::class, false, $subscribers),
            $entry('fx.veto.requested', FxVetoRequested::class, true, []),
        ], 'handlers' => $handlers ?? ['fx.local_probe' => FxLocalProbe::class]];
    }
}
