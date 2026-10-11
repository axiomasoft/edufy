<?php

declare(strict_types=1);

// CI installs each fixture owner separately; its providers and ORM never enter the consumer app.
$root = dirname(__DIR__, 2);
$service = $argv[1] ?? '';
if (! preg_match('/^[a-z][a-z0-9_-]*$/D', $service) || ! is_file($root.'/apps/'.$service.'/service.json')) {
    fwrite(STDERR, "owner-fixture-apps: known service required\n");
    exit(64);
}

$serviceManifest = json_decode(file_get_contents($root.'/apps/'.$service.'/service.json'), true, flags: JSON_THROW_ON_ERROR);
$paths = [$root.'/apps/'.$service.'/tests/owner-boundaries.json'];
foreach ($serviceManifest['modules'] as $module) {
    $paths[] = $root.'/modules/'.$service.'/'.$module.'/tests/owner-boundaries.json';
}

$owners = [];
foreach ($paths as $path) {
    if (! is_file($path)) {
        continue;
    }
    $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $declared = $fixture['owners'] ?? [];
    foreach ($fixture['tests'] ?? [] as $test) {
        $declared = array_merge($declared, $test['owners'] ?? []);
    }
    foreach ($declared as $owner) {
        if (! is_string($owner) || ! preg_match('/^[a-z][a-z0-9_-]*$/D', $owner) || ! is_file($root.'/apps/'.$owner.'/service.json')) {
            fwrite(STDERR, "owner-fixture-apps: unknown fixture owner in {$path}\n");
            exit(65);
        }
        if ($owner !== $service) {
            $owners[$owner] = true;
        }
    }
}
ksort($owners);
echo implode(' ', array_keys($owners)).PHP_EOL;
