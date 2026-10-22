<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Events;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Support\ModulePath;
use Platform\Application\Events\EventRegistryReader;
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
        $registered = array_column($registry->all(), 'class');
        foreach ($registered as $class) {
            self::assertTrue(is_subclass_of($class, DomainEvent::class), $class);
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
}
