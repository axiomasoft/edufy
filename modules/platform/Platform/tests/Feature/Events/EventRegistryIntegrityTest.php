<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Events;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Support\ModulePath;
use Edufy\Outbox\PolicySnapshotInvalidator;
use Edufy\Runtime\CapabilityUnavailable;
use LogicException;
use Platform\Application\Events\EventRegistryReader;
use ReflectionClass;
use Tests\TestCase;

/** Platform compiles only its own event registry. Other services are not on this app's path. */
final class EventRegistryIntegrityTest extends TestCase
{
    public function test_compiles_product_declarations_against_committed_history_and_covers_all_event_classes(): void
    {
        $path = ModulePath::resolve(base_path(), 'Platform/resources/events-registry.json');
        if (! is_file($path)) {
            $path = dirname(base_path(), 2).'/modules/platform/Platform/resources/events-registry.json';
        }
        self::assertFileExists($path);
        $document = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $modules = [['name' => 'Platform', 'module_short' => 'platform']];
        $registry = new EventRegistryReader(container: $this->app, documents: ['Platform' => $document], modules: $modules);
        $importPath = dirname((new ReflectionClass(PolicySnapshotInvalidator::class))->getFileName(), 2).'/resources/settings-snapshot-changed.json';
        $import = json_decode((string) file_get_contents($importPath), true, flags: JSON_THROW_ON_ERROR);
        $definition = $document['events'][1];
        $definition['emitters'] = [];
        $definition['subscribers'] = [];
        self::assertSame($definition, $import, 'Consumer envelope metadata must match the owner event.');
        foreach ($document['events'] as $entry) {
            $owned = $registry->definition($entry['name'], $entry['schema_version']);
            self::assertTrue(is_subclass_of($owned['class'], DomainEvent::class), $owned['class']);
        }
        foreach ($document['imports'] as $entry) {
            $imported = $registry->definition($entry['name'], $entry['schema_version']);
            self::assertSame([], $imported['emitters']);
            self::assertFalse(class_exists($imported['class']));
        }
        self::assertIsArray($document['events'] ?? null);
    }

    public function test_platform_registry_names_are_owned_by_platform(): void
    {
        $path = dirname(base_path(), 2).'/modules/platform/Platform/resources/events-registry.json';
        if (! is_file($path)) {
            $path = ModulePath::resolve(base_path(), 'Platform/resources/events-registry.json');
        }
        $document = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document['events'] ?? null);
        foreach ($document['events'] ?? [] as $event) {
            self::assertSame('Platform', $event['owner_module']);
            self::assertStringStartsWith('platform.', $event['name']);
        }
    }

    public function test_remote_snapshot_recipients_are_routing_keys_and_local_missing_handlers_are_rejected(): void
    {
        $path = ModulePath::resolve(base_path(), 'Platform/resources/events-registry.json');
        $document = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $modules = [['name' => 'Platform', 'module_short' => 'platform']];
        $registry = new EventRegistryReader($this->app, ['Platform' => $document], $modules);
        self::assertSame([
            'ai.policy_snapshot_invalidator', 'commerce.policy_snapshot_invalidator', 'community.policy_snapshot_invalidator',
            'content.policy_snapshot_invalidator', 'government.policy_snapshot_invalidator', 'identity.policy_snapshot_invalidator',
            'moderation.policy_snapshot_invalidator', 'notifications.policy_snapshot_invalidator', 'school.policy_snapshot_invalidator',
        ], $registry->definition('platform.settings.snapshot_changed', 2)['subscribers']);
        try {
            $registry->subscriber('moderation.policy_snapshot_invalidator');
            self::fail('A foreign recipient must not resolve a local handler.');
        } catch (CapabilityUnavailable) {
            self::assertArrayNotHasKey('moderation.policy_snapshot_invalidator', $document['handlers']);
        }

        $document['events'][0]['subscribers'][] = 'platform.missing_handler';
        $this->expectException(LogicException::class);
        new EventRegistryReader($this->app, ['Platform' => $document], $modules);
    }
}
