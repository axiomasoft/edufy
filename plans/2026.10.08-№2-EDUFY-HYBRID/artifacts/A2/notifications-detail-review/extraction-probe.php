<?php

declare(strict_types=1);

$fixture = $argv[1];
$loader = require $fixture.'/vendor/autoload.php';
$expected = json_decode(file_get_contents($fixture.'/expected.json'), true, 512, JSON_THROW_ON_ERROR);
$paths = [];
foreach ($expected['moves'] as $move) {
    $class = $move['class'];
    $path = realpath($loader->findFile($class));
    if ($path !== $fixture.'/'.$move['destination']) { throw new LogicException('Wrong classmap '.$class.': '.$path); }
    if (! class_exists($class) && ! interface_exists($class)) { throw new LogicException('Missing '.$class); }
    if ((new ReflectionClass($class))->getFileName() !== $path) { throw new LogicException('Wrong declaration source.'); }
    $paths[$class] = $move['destination'];
}
foreach ($expected['helpers'] as $class) {
    if (! class_exists($class) || ! is_subclass_of($class, Notifications\Contracts\CategoryRegistrar::class)) { throw new LogicException('Missing helper signature closure.'); }
}
$valid = new Notifications\Contracts\CategoryDefinition(new Notifications\Contracts\CategoryKey('clubs'), [Notifications\Contracts\NotificationChannel::InApp], 'Original validation');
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
foreach ($invalid as $case => $operation) {
    try { $operation(); throw new LogicException('Validation bypass '.$case); } catch (InvalidArgumentException $e) { $results[$case] = $e->getMessage(); }
}
new Notifications\Contracts\CategoryKey(str_repeat('a', 30));
echo json_encode(['status' => 'PASS_fresh_Composer_exact_declarations_only', 'php' => PHP_VERSION, 'classmap' => $paths, 'helpers_declared' => count($expected['helpers']), 'helpers_executed' => 0, 'invalid_cases' => $results, 'category_count' => count(Notifications\Contracts\NotificationCategory::cases()), 'channel_count' => count(Notifications\Contracts\NotificationChannel::cases()), 'included_files' => array_map(static fn (string $p): string => str_replace($fixture.'/', '', $p), get_included_files()), 'provider_boot' => false, 'business' => false], JSON_THROW_ON_ERROR).PHP_EOL;
