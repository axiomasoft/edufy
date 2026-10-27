<?php

declare(strict_types=1);
use Notifications\Tests\Support\CategoryCatalogFiles;

// Exact legacy values were verified against all 11 registrars before their P4.7 retirement.
// Reuse the existing explicit expected definitions; no foreign PHP or application is loaded.
require dirname(__DIR__, 2).'/modules/notifications/Notifications/tests/Support/CategoryCatalogFiles.php';

$root = dirname(__DIR__, 2);
$expected = [];
foreach (CategoryCatalogFiles::expected() as $key => $entry) {
    $expected[$key] = ['producer' => $entry['producer'], 'key' => $key, 'module_short' => $entry['owner_module'],
        ...array_diff_key($entry, ['producer' => true, 'owner_module' => true])];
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
$normalize = static function (array $value) use (&$normalize): array {
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(static fn (mixed $item): mixed => is_array($item) ? $normalize($item) : $item, $value);
};
if ($normalize($actual) !== $normalize($expected)) {
    throw new RuntimeException('Notification catalogs differ from the full legacy definitions/defaults/owners or native manual floor.');
}
// This new HTTP-only grant is supported by the historical ExternalIntentTest path, not a legacy registrar.
if ($additionalIntentProducers !== ['crisis' => ['owner' => 'ai', 'services' => ['school']]]) {
    throw new RuntimeException('Unexpected additional notification intent producer grants.');
}
echo 'notification catalog parity: '.count($actual).' exact legacy definitions including native floor; sole AI crisis -> school HTTP grant'.PHP_EOL;
