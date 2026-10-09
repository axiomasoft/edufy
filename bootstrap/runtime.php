<?php

declare(strict_types=1);

// LEGACY (ADR-006, P0 marker): retired single-root runtime preflight; deleted in A2.5. Do not extend.

/** This file deliberately has no Composer or Laravel dependency. */
function edufy_runtime_environment(string $name): ?string
{
    $values = [];
    foreach ([getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null] as $value) {
        if ($value !== false && $value !== null) {
            if (! is_string($value)) {
                throw new RuntimeException("Invalid runtime environment {$name}.");
            }
            $values[] = $value;
        }
    }
    $values = array_values(array_unique($values));
    if (count($values) > 1) {
        throw new RuntimeException("Conflicting runtime environment {$name}.");
    }

    return $values[0] ?? null;
}

function edufy_runtime_canonical(mixed $value): string
{
    $normalize = function (mixed $item) use (&$normalize): mixed {
        if (is_float($item)) {
            throw new RuntimeException('Runtime identity must not contain floating point values.');
        }
        if (is_object($item)) {
            $fields = get_object_vars($item);
            ksort($fields, SORT_STRING);
            $result = new stdClass;
            foreach ($fields as $key => $field) {
                $result->{$key} = $normalize($field);
            }

            return $result;
        }
        if (is_array($item)) {
            if (! array_is_list($item)) {
                ksort($item, SORT_STRING);
            }

            return array_map($normalize, $item);
        }

        return $item;
    };

    return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function edufy_runtime_path(string $base, string $relative): string
{
    if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '\\')
        || str_starts_with($relative, '/') || preg_match('~(^|/)\.{1,2}(/|$)|//~', $relative)) {
        throw new RuntimeException('Invalid runtime relative path.');
    }
    $path = rtrim($base, '/');
    foreach (explode('/', $relative) as $component) {
        $path .= '/'.$component;
        if (is_link($path)) {
            throw new RuntimeException('Runtime paths must not contain symlinks.');
        }
    }

    return $path;
}

function edufy_runtime_json(string $path): array
{
    if (! is_file($path) || is_link($path)) {
        throw new RuntimeException('Missing runtime JSON: '.basename($path));
    }
    $data = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($data)) {
        throw new RuntimeException('Runtime JSON must be an object.');
    }

    return $data;
}

/** Pre-Composer digest join; fresh AST/source acceptance remains a release prerequisite. */
function edufy_runtime_di_join(string $basePath, array $artifact, array $composition, string $runtime, string $process): void
{
    $selected = $composition['profiles'][$runtime]['processes'][$process];
    $di = $selected['di_admission'] ?? null;
    if (! is_array($di) || ($di['schema_version'] ?? null) !== 1 || ($di['audit']['path'] ?? null) !== 'runtime/di-admission.json') {
        throw new RuntimeException('Selected DI admission is required.');
    }
    $read = static function (string $path, string $expected) use ($basePath, $artifact): array {
        $absolute = edufy_runtime_path($basePath, $path);
        if (($artifact['files'][$path] ?? null) !== $expected || ! is_file($absolute)
            || ! hash_equals($expected, hash_file('sha256', $absolute))) {
            throw new RuntimeException('DI inventory digest mismatch: '.$path);
        }
        return edufy_runtime_json($absolute);
    };
    $audit = $read('runtime/di-admission.json', $di['audit']['sha256']);
    $recipes = $read('architecture/composition/runtime-di-bindings.json', $di['recipes_sha256']);
    $keys = array_keys($audit); sort($keys);
    $expectedKeys = ['schema_version', 'files', 'members', 'registrations', 'attributes', 'guard_bridges']; sort($expectedKeys);
    if ($keys !== $expectedKeys || $audit['schema_version'] !== 1 || ($recipes['schema_version'] ?? null) !== 1) {
        throw new RuntimeException('Invalid DI audit/recipe schema.');
    }
    foreach ($audit['files'] as $path => $hash) {
        $absolute = edufy_runtime_path($basePath, $path);
        if (($artifact['files'][$path] ?? null) !== $hash || ! is_file($absolute) || ! hash_equals($hash, hash_file('sha256', $absolute))) {
            throw new RuntimeException('DI source inventory mismatch: '.$path);
        }
    }
    foreach (['members', 'registrations', 'attributes'] as $field) {
        foreach ($audit[$field] as $row) {
            if (($audit['files'][$row['path']] ?? null) !== $row['sha256']) {
                throw new RuntimeException('DI descriptor/source mismatch.');
            }
        }
    }
    $providers = []; $recordIds = $selected['records']; $recipeIds = [];
    foreach ($recordIds as $id) {
        $record = $composition['records'][$id];
        if ($record['kind'] === 'provider' && in_array($record['target'], $selected['providers'], true)) { $providers[] = $id; }
    }
    $seen = [];
    foreach ($recipes['recipes'] as $recipe) {
        if (isset($seen[$recipe['id']]) || ($audit['files'][$recipe['source']['path']] ?? null) !== $recipe['source']['sha256']) {
            throw new RuntimeException('DI recipe source or duplicate mismatch.');
        }
        $seen[$recipe['id']] = true;
        if (in_array($process, $recipe['roles'], true) && (in_array($recipe['provider'], $providers, true)
            || in_array($recipe['provider'], ['Illuminate\\Foundation\\Application', 'App\\Runtime\\RuntimeApplication'], true))) {
            $recipeIds[] = $recipe['id'];
        }
    }
    sort($providers, SORT_STRING); sort($recordIds, SORT_STRING); sort($recipeIds, SORT_STRING);
    $policy = ['schema_version' => 1, 'runtime' => $runtime, 'process' => $process,
        'providers' => $providers, 'records' => $recordIds, 'recipes' => $recipeIds];
    if (! hash_equals($di['policy_sha256'], hash('sha256', edufy_runtime_canonical($policy)))) {
        throw new RuntimeException('DI role policy digest mismatch.');
    }
    if (! isset($artifact['files']['vendor/composer/autoload_classmap.php'])) {
        throw new RuntimeException('DI authenticated classmap is required.');
    }
}

/** @return array<string, mixed> */
function edufy_runtime_preflight(string $basePath): array
{
    $basePath = rtrim($basePath, '/');
    $runtime = edufy_runtime_environment('APP_RUNTIME');
    $process = edufy_runtime_environment('APP_PROCESS');
    foreach (['APP_RUNTIME' => $runtime, 'APP_PROCESS' => $process] as $name => $value) {
        if (! is_string($value) || ! preg_match('/^[a-z][a-z0-9_]*$/D', $value)) {
            throw new RuntimeException("{$name} is required and must be explicit.");
        }
    }
    $artifactPath = edufy_runtime_path($basePath, 'artifact.json');
    $artifact = edufy_runtime_json($artifactPath);
    if (($artifact['schema_version'] ?? null) !== 1 || ($artifact['runtime'] ?? null) !== $runtime
        || ! in_array($process, $artifact['allowed_processes'] ?? [], true)) {
        throw new RuntimeException('Runtime/process does not match the artifact.');
    }
    $revision = $artifact['revision'] ?? '';
    if (! is_string($revision) || ! preg_match('/^[a-f0-9]{40,64}$/D', $revision)) {
        throw new RuntimeException('Artifact revision is not immutable.');
    }
    if (($override = edufy_runtime_environment('APP_REVISION')) !== null && $override !== $revision) {
        throw new RuntimeException('APP_REVISION cannot override the artifact.');
    }
    if (($artifact['composition_path'] ?? null) !== 'runtime/composition.json') {
        throw new RuntimeException('Invalid composition path.');
    }
    $compositionPath = edufy_runtime_path($basePath, $artifact['composition_path']);
    if (! is_file($compositionPath) || ! hash_equals($artifact['composition_sha256'] ?? '', hash_file('sha256', $compositionPath))) {
        throw new RuntimeException('Composition digest mismatch.');
    }
    $composition = edufy_runtime_json($compositionPath);
    $profile = $composition['profiles'][$runtime] ?? null;
    $selected = $profile['processes'][$process] ?? null;
    if (! is_array($selected) || array_keys($composition['profiles'] ?? []) !== [$runtime]) {
        throw new RuntimeException('Artifact must contain exactly its owner composition.');
    }
    // Preserve JSON objects, including {}, when reproducing the compiler digest.
    $document = json_decode(file_get_contents($compositionPath), flags: JSON_THROW_ON_ERROR);
    $selectedObject = $document->profiles->{$runtime}->processes->{$process};
    $records = new stdClass;
    foreach ($selected['records'] ?? [] as $id) {
        if (! is_string($id) || ! isset($document->records->{$id})) {
            throw new RuntimeException('Composition references an unknown record.');
        }
        $records->{$id} = $document->records->{$id};
    }
    $digest = hash('sha256', edufy_runtime_canonical((object) ['process' => $selectedObject, 'records' => $records]));
    if (! hash_equals($artifact['process_composition_sha256'][$process] ?? '', $digest)) {
        throw new RuntimeException('Process composition digest mismatch.');
    }
    if (! is_array($artifact['files'] ?? null) || $artifact['files'] === []) {
        throw new RuntimeException('Artifact file inventory is required.');
    }
    foreach ($artifact['files'] as $relative => $expected) {
        $path = edufy_runtime_path($basePath, $relative);
        if (! is_string($expected) || ! preg_match('/^[a-f0-9]{64}$/D', $expected)
            || ! is_file($path) || ! hash_equals($expected, hash_file('sha256', $path))) {
            throw new RuntimeException('Artifact file digest mismatch: '.$relative);
        }
    }
    foreach (['vendor/autoload.php', 'bootstrap/app.php', 'bootstrap/runtime.php', 'app/Runtime/CacheIdentity.php', 'runtime/composition.json'] as $required) {
        if (! isset($artifact['files'][$required])) {
            throw new RuntimeException('Artifact omitted required input: '.$required);
        }
    }
    edufy_runtime_di_join($basePath, $artifact, $composition, $runtime, $process);
    $context = defined('EDUFY_RUNTIME_CONTEXT') ? EDUFY_RUNTIME_CONTEXT : 'runtime';
    if (! in_array($context, ['runtime', 'build', 'test'], true)) {
        throw new RuntimeException('Unknown runner context.');
    }
    $identityRoot = edufy_runtime_path($basePath, 'storage/runtimes/'.$runtime.'/'.$process.'/'.$revision.'/'.$digest);
    $storageRoot = $identityRoot.'/storage';
    if (defined('EDUFY_RUNTIME_BUILD_GENERATION')) {
        if ($context !== 'build' || ! preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', EDUFY_RUNTIME_BUILD_GENERATION)) {
            throw new RuntimeException('Invalid cache build generation.');
        }
        $identityRoot .= '/build-'.EDUFY_RUNTIME_BUILD_GENERATION;
    }
    $receipt = [
        'base_path' => $basePath, 'runtime' => $runtime, 'process' => $process,
        'revision' => $revision, 'composition_sha256' => $digest,
        'artifact_sha256' => hash_file('sha256', $artifactPath),
        'cache_root' => $identityRoot.'/bootstrap', 'storage_root' => $storageRoot,
        'context' => $context, 'composition' => $composition, 'artifact' => $artifact,
    ];
    foreach (['APP_CONFIG_CACHE' => 'config.php', 'APP_ROUTES_CACHE' => 'routes-v7.php',
        'APP_EVENTS_CACHE' => 'events.php', 'APP_SERVICES_CACHE' => 'services.php',
        'APP_PACKAGES_CACHE' => 'packages.php'] as $name => $filename) {
        if (($override = edufy_runtime_environment($name)) !== null && $override !== $receipt['cache_root'].'/'.$filename) {
            throw new RuntimeException('Foreign cache path override: '.$name);
        }
    }
    foreach (['LARAVEL_STORAGE_PATH', 'APP_STORAGE_PATH'] as $name) {
        if (($override = edufy_runtime_environment($name)) !== null && $override !== $receipt['storage_root']) {
            throw new RuntimeException('Foreign storage path override.');
        }
    }
    if (($override = edufy_runtime_environment('COMPOSER_VENDOR_DIR')) !== null && $override !== $basePath.'/vendor') {
        throw new RuntimeException('Foreign Composer vendor path override.');
    }
    if (! class_exists(App\Runtime\CacheIdentity::class, false)) {
        require_once $basePath.'/app/Runtime/CacheIdentity.php';
    }
    (new App\Runtime\CacheIdentity($receipt))->verify();

    return $receipt;
}
