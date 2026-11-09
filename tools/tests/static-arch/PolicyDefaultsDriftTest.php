<?php

declare(strict_types=1);

/*
 * Owner-local fixture policy (owner decision 2026-10-15): module test fixtures that seed the local policy snapshot copy platform catalog
 * defaults (modules/*\/*\/tests/Support/*Policy.php `DEFAULTS`). Until platform publishes a settings-defaults contract,
 * every copied key must exist in modules/platform/Platform/config/settings.php with the identical default_value.
 */
it('keeps module policy fixture defaults equal to the platform settings catalog', function (): void {
    $catalog = [];
    foreach ((require base_path('modules/platform/Platform/config/settings.php'))['definitions'] as $definition) {
        $catalog[$definition['key']] = $definition['default_value'] ?? null;
    }
    $fixtures = glob(base_path('modules/*/*/tests/Support/*Policy.php')) ?: [];
    expect(count($fixtures) > 0)->toBe(true);

    $violations = [];
    foreach ($fixtures as $file) {
        $source = (string) file_get_contents($file);
        if (preg_match('/^namespace\s+([^;]+);.*?final class (\w+)/ms', $source, $m) !== 1 || ! str_contains($source, 'const DEFAULTS')) {
            continue;
        }
        $class = $m[1].'\\'.$m[2];
        if (! class_exists($class, false)) {
            require_once $file;
        }
        foreach (constant($class.'::DEFAULTS') as $key => $value) {
            if (! array_key_exists($key, $catalog)) {
                $violations[] = "{$class}: {$key} is not in the platform catalog";
            } elseif ($catalog[$key] !== $value) {
                $violations[] = "{$class}: {$key} = ".json_encode($value).' but the catalog default is '.json_encode($catalog[$key]);
            }
        }
    }

    expect($violations)->toBe([]);
});
