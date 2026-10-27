<?php

declare(strict_types=1);

// Pre-cutover parity only. Executes the legacy pure declarations with their own DTO defaults,
// outside every application and image; never registers categories in a runtime or database.
$root = dirname(__DIR__, 2);
// Clubs deliberately denies remote registration today. This test collects its data declaration only;
// it does not claim protocol admission or change the production capability catalog.
final class CatalogParityAdmission
{
    public static function require(string $capability): void
    {
        if ($capability !== 'school.events.notifications_category') {
            throw new LogicException('Unexpected dependency in a category declaration.');
        }
    }
}
class_alias(CatalogParityAdmission::class, 'Clubs\\Infrastructure\\Composition\\SchoolAdmission');
$producers = [];
$namespaces = [];
foreach (glob($root.'/modules/*/*/src/Infrastructure/Notifications/RegisterCategories.php') as $file) {
    $moduleRoot = dirname($file, 4);
    $manifest = json_decode(file_get_contents($moduleRoot.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $module = $manifest['extra']['edufy'];
    $namespaces[$module['module'].'\\'] = $moduleRoot.'/src/';
    $producers[] = $module;
}
spl_autoload_register(static function (string $class) use ($namespaces): void {
    foreach ($namespaces as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $directory.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }
});
$registry = new class implements
    AiCore\Application\Ports\Notifications\CategoryRegistry,
    Billing\Application\Ports\Notifications\CategoryRegistry,
    Marketplace\Application\Ports\Notifications\CategoryRegistry,
    Messenger\Application\Ports\Notifications\CategoryRegistry,
    Social\Application\Ports\Notifications\CategoryRegistry,
    Government\Application\Ports\Notifications\CategoryRegistry,
    Moderation\Application\Ports\Notifications\CategoryRegistry,
    Showcase\Application\Ports\Notifications\CategoryRegistry,
    Contingent\Application\Ports\Notifications\CategoryRegistry,
    Journal\Application\Ports\Notifications\CategoryRegistry,
    Clubs\Application\Ports\Notifications\CategoryRegistry
{
    public array $definitions = [];

    public array $module;

    public function register(mixed $definition): void
    {
        $key = $definition->key->value;
        if (isset($this->definitions[$key])) {
            throw new RuntimeException('Duplicate legacy category '.$key);
        }
        $this->definitions[$key] = [
            'producer' => $this->module['service'], 'key' => $key, 'module_short' => $this->module['short'],
            'allowed_channels' => array_column($definition->allowedChannels, 'value'), 'description' => $definition->description,
            'is_crisis_floor' => $definition->isCrisisFloor, 'default_enabled' => $definition->defaultEnabled, 'is_active' => $definition->isActive,
        ];
    }

    public function definition(mixed $category): never
    {
        throw new LogicException('A declaration must not query runtime categories.');
    }

    public function assertEmitter(mixed $category, string $moduleShort): void
    {
        throw new LogicException('A declaration must not query runtime ownership.');
    }
};
foreach ($producers as $module) {
    $registry->module = $module;
    $class = $module['module'].'\\Infrastructure\\Notifications\\RegisterCategories';
    (new $class)->register($registry);
}
$actual = [];
$additionalIntentProducers = [];
foreach (glob($root.'/contracts/*/notifications/v1/categories.json') as $file) {
    $document = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    foreach ($document['categories'] as $entry) {
        if (isset($actual[$entry['key']])) {
            throw new RuntimeException('Duplicate catalog category '.$entry['key']);
        }
        if (isset($entry['additional_intent_producers'])) {
            $additionalIntentProducers[$entry['key']] = ['owner' => $document['producer'], 'services' => $entry['additional_intent_producers']];
            unset($entry['additional_intent_producers']);
        }
        $actual[$entry['key']] = ['producer' => $document['producer'], ...$entry];
    }
}
// The native manual floor was not in RegisterCategories; its actual projection is also tested by CatalogSyncCommandTest.
$registry->definitions['moderation_crisis'] = [
    'producer' => 'moderation', 'key' => 'moderation_crisis', 'module_short' => 'moderation',
    'allowed_channels' => ['inapp'], 'description' => 'Mandatory manual moderation review',
    'is_crisis_floor' => true, 'default_enabled' => true, 'is_active' => true,
];
$normalize = static function (array $value) use (&$normalize): array {
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(static fn (mixed $item): mixed => is_array($item) ? $normalize($item) : $item, $value);
};
if ($normalize($actual) !== $normalize($registry->definitions)) {
    throw new RuntimeException('Notification catalogs differ from the full legacy definitions/defaults/owners or native manual floor.');
}
// This new HTTP-only grant is supported by the historical ExternalIntentTest path, not a legacy registrar.
if ($additionalIntentProducers !== ['crisis' => ['owner' => 'ai', 'services' => ['school']]]) {
    throw new RuntimeException('Unexpected additional notification intent producer grants.');
}
echo 'notification catalog parity: '.count($producers).' registrars, '.count($actual).' exact definitions including native floor'.PHP_EOL;
