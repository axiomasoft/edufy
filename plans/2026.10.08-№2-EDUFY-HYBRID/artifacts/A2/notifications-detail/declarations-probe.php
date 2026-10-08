<?php

declare(strict_types=1);

// Standalone original-source compatibility evidence. No Composer/Laravel boot,
// registry implementation, helper execution, DB, dispatch or network.
$root = dirname(__DIR__, 5);
$names = ['CategoryRegistrar', 'CategoryRegistry', 'CategoryDefinition', 'CategoryKey', 'NotificationCategory', 'NotificationChannel'];
$autoload = [];
spl_autoload_register(static function (string $class) use ($root, $names, &$autoload): void {
    $prefix = 'Notifications\\Contracts\\';
    $name = str_starts_with($class, $prefix) ? substr($class, strlen($prefix)) : '';
    if (! in_array($name, $names, true)) {
        $autoload[] = $class;
        throw new LogicException('Unexpected declaration dependency: '.$class);
    }
    require $root.'/Modules/Notifications/src/Contracts/'.$name.'.php';
});
foreach ($names as $name) {
    $class = 'Notifications\\Contracts\\'.$name;
    if (! class_exists($class) && ! interface_exists($class)) {
        throw new LogicException('Missing declaration '.$class);
    }
}
$helpers = [];
foreach (glob($root.'/Modules/*/src/Infrastructure/Notifications/RegisterCategories.php') as $path) {
    require $path;
    $module = basename(dirname($path, 4));
    $class = $module.'\\Infrastructure\\Notifications\\RegisterCategories';
    $reflection = new ReflectionClass($class);
    if (! $reflection->implementsInterface(Notifications\Contracts\CategoryRegistrar::class)) {
        throw new LogicException('Category helper no longer implements registrar.');
    }
    $helpers[] = $class;
}
$valid = new Notifications\Contracts\CategoryDefinition(
    key: new Notifications\Contracts\CategoryKey('clubs'),
    allowedChannels: [Notifications\Contracts\NotificationChannel::InApp],
    description: 'Clubs: clubs',
);
$floor = new Notifications\Contracts\CategoryDefinition(
    key: new Notifications\Contracts\CategoryKey('crisis'),
    allowedChannels: Notifications\Contracts\NotificationChannel::cases(),
    description: 'Crisis floor', isCrisisFloor: true,
);
$invalid = [
    'empty_key' => fn () => new Notifications\Contracts\CategoryKey(''),
    'uppercase_key' => fn () => new Notifications\Contracts\CategoryKey('Clubs'),
    'too_long_key' => fn () => new Notifications\Contracts\CategoryKey(str_repeat('a', 31)),
    'empty_channels' => fn () => new Notifications\Contracts\CategoryDefinition($valid->key, [], ''),
    'floor_without_inapp' => fn () => new Notifications\Contracts\CategoryDefinition($valid->key, [Notifications\Contracts\NotificationChannel::Email], '', true),
    'floor_disabled' => fn () => new Notifications\Contracts\CategoryDefinition($valid->key, [Notifications\Contracts\NotificationChannel::InApp], '', true, false),
    'floor_inactive' => fn () => new Notifications\Contracts\CategoryDefinition($valid->key, [Notifications\Contracts\NotificationChannel::InApp], '', true, true, false),
];
$results = [];
foreach ($invalid as $case => $factory) {
    try {
        $factory();
        throw new LogicException('Expected original validation failure: '.$case);
    } catch (InvalidArgumentException $exception) {
        $results[$case] = ['exception' => $exception::class, 'message' => $exception->getMessage()];
    }
}
new Notifications\Contracts\CategoryKey(str_repeat('a', 30));
require $root.'/Modules/Contingent/src/Contracts/TransferNotifier.php';
sort($helpers);
echo json_encode([
    'status' => 'standalone_declaration_compatibility_only', 'php' => PHP_VERSION,
    'sapi' => PHP_SAPI, 'helpers_declared' => $helpers, 'helpers_executed' => 0,
    'foreign_autoload_attempts' => $autoload, 'category_count' => count(Notifications\Contracts\NotificationCategory::cases()),
    'channel_count' => count(Notifications\Contracts\NotificationChannel::cases()),
    'valid_key' => $valid->key->value, 'floor' => $floor->isCrisisFloor,
    'invalid_cases' => $results,
    'reverse_port_methods' => array_map(static fn (ReflectionMethod $method): string => $method->name, (new ReflectionClass(Contingent\Contracts\TransferNotifier::class))->getMethods()),
    'provider_invoked' => false, 'composer_projection' => false,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
