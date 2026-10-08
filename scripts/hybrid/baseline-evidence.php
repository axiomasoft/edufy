<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\ModuleTestSelection;
use Tests\Support\TestResourceGuard;

require dirname(__DIR__, 2).'/tests/bootstrap.php';

if (($argv[1] ?? null) === 'compare') {
    $discovered = ModuleTestSelection::discoveryIds($argv[2]);
    $junit = ModuleTestSelection::junitIds($argv[3]);
    $events = ModuleTestSelection::eventIds($argv[4]);
    ModuleTestSelection::assertUniqueIds($discovered, 'discovery');
    ModuleTestSelection::assertUniqueIds($junit, 'junit');
    ModuleTestSelection::assertUniqueIds($events, 'events');
    ModuleTestSelection::assertSameIds($discovered, $junit);
    ModuleTestSelection::assertSameInternalIds($discovered, $events);
    echo json_encode(['discovered' => $discovered, 'junit' => $junit, 'events' => $events], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
TestResourceGuard::assertSafe($app);
$migrator = $app->make('migrator');
$paths = array_merge([database_path('migrations')], $migrator->paths());
$migrations = [];
foreach ($migrator->getMigrationFiles($paths) as $name => $path) {
    $migrations[$name] = ['path' => str_replace(base_path().'/', '', $path), 'sha256' => hash_file('sha256', $path)];
}
echo json_encode([
    'composition' => getenv('TEST_LEGACY_COMPOSITION'),
    'providers' => array_keys(array_filter($app->getLoadedProviders())),
    'migration_paths' => array_map(static fn (string $path): string => str_replace(base_path().'/', '', $path), $paths),
    'migrations' => $migrations,
    'note' => 'Historical all-provider composition; this is not isolated service/module proof.',
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
