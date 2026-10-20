<?php

declare(strict_types=1);

/**
 * Shared helpers for tools/bin/{workspace,new-service,new-module,isolation,image} (ADR-006, Service_Monorepo_Standard).
 * Pure PHP (no Composer autoload) so the tools run before any vendor exists.
 */

namespace EdufyTools;

const SERVICE_ID = '/^[a-z][a-z0-9]*$/D';
const MODULE_NAME = '/^[A-Z][A-Za-z0-9]*$/D';

function root(): string
{
    return dirname(__DIR__, 3);
}

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit($code);
}

/** @return array<mixed> */
function readJson(string $path): array
{
    $raw = @file_get_contents($path);
    if ($raw === false) {
        throw new \RuntimeException("cannot read {$path}");
    }
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($data)) {
        throw new \RuntimeException("{$path}: JSON object expected");
    }

    return $data;
}

/**
 * JSON Schema subset used by the service/module manifests, without Composer dependencies.
 * Decode instances and schemas as objects to distinguish {} from [], including in enum values.
 *
 * @return list<string> instance paths and violations
 */
function validateJsonSchema(mixed $value, array|\stdClass|bool $schema, string $path = '$'): array
{
    if (is_bool($schema)) {
        return $schema ? [] : [$path.': value is not allowed'];
    }
    $schema = (array) $schema;
    if (isset($schema['type'])) {
        $types = (array) $schema['type'];
        $matches = false;
        foreach ($types as $type) {
            $matches = $matches || match ($type) {
                'object' => $value instanceof \stdClass,
                'array' => is_array($value) && array_is_list($value),
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };
        }
        if (! $matches) {
            return [$path.': expected type '.implode('|', $types)];
        }
    }

    $errors = [];
    if (isset($schema['enum'])) {
        $matches = false;
        foreach ($schema['enum'] as $candidate) {
            $matches = $matches || jsonSchemaValuesEqual($value, $candidate);
        }
        if (! $matches) {
            $errors[] = $path.': value is not in enum';
        }
    }
    if (is_string($value) && isset($schema['pattern']) && preg_match('~'.str_replace('~', '\\~', $schema['pattern']).'~u', $value) !== 1) {
        $errors[] = $path.': string does not match pattern '.$schema['pattern'];
    }
    if ($value instanceof \stdClass) {
        foreach ($schema['required'] ?? [] as $name) {
            if (! property_exists($value, $name)) {
                $errors[] = $path.'.'.$name.': required property is missing';
            }
        }
        $properties = (array) ($schema['properties'] ?? []);
        foreach (get_object_vars($value) as $name => $property) {
            if (array_key_exists($name, $properties)) {
                $errors = [...$errors, ...validateJsonSchema($property, $properties[$name], $path.'.'.$name)];
            } elseif (($schema['additionalProperties'] ?? true) === false) {
                $errors[] = $path.'.'.$name.': additional property is not allowed';
            } elseif (is_array($schema['additionalProperties'] ?? null) || ($schema['additionalProperties'] ?? null) instanceof \stdClass) {
                $errors = [...$errors, ...validateJsonSchema($property, $schema['additionalProperties'], $path.'.'.$name)];
            }
        }
    }
    if (is_array($value)) {
        if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
            $errors[] = $path.': expected at least '.$schema['minItems'].' items';
        }
        foreach ($value as $index => $item) {
            if (isset($schema['items'])) {
                $errors = [...$errors, ...validateJsonSchema($item, $schema['items'], $path.'['.$index.']')];
            }
            if (($schema['uniqueItems'] ?? false) === true) {
                for ($previous = 0; $previous < $index; $previous++) {
                    if (jsonSchemaValuesEqual($item, $value[$previous])) {
                        $errors[] = $path.'['.$index.']: duplicate item (uniqueItems)';

                        break;
                    }
                }
            }
        }
    }

    return $errors;
}

/** JSON equality: object key order is irrelevant, numbers compare by value, scalar types remain distinct. */
function jsonSchemaValuesEqual(mixed $left, mixed $right): bool
{
    if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
        return $left == $right;
    }
    if ($left instanceof \stdClass && $right instanceof \stdClass) {
        $left = get_object_vars($left);
        $right = get_object_vars($right);
        ksort($left);
        ksort($right);
    }
    if (is_array($left) && is_array($right)) {
        if (array_keys($left) !== array_keys($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (! jsonSchemaValuesEqual($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    return $left === $right;
}

/** @return list<string> W11 schema and JSON errors, before consumers use the manifest data. */
function manifestSchemaErrors(string $root): array
{
    $errors = [];
    foreach (['service' => 'apps/*/service.json', 'module' => 'modules/*/*/composer.json'] as $kind => $pattern) {
        $schemaPath = 'architecture/schemas/'.$kind.'.schema.json';
        try {
            $raw = @file_get_contents($root.'/'.$schemaPath);
            if ($raw === false) {
                throw new \RuntimeException('cannot read schema');
            }
            $schema = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            if (! $schema instanceof \stdClass && ! is_bool($schema)) {
                throw new \RuntimeException('JSON Schema object or boolean expected');
            }
        } catch (\JsonException|\RuntimeException $exception) {
            $errors[] = 'W11 '.$schemaPath.': '.$exception->getMessage();

            continue;
        }
        foreach (glob($root.'/'.$pattern) ?: [] as $file) {
            $relative = substr($file, strlen($root) + 1);
            $raw = file_get_contents($file);
            if ($raw === false) {
                $errors[] = 'W11 '.$relative.': cannot read manifest';

                continue;
            }
            try {
                $document = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                $errors[] = 'W11 '.$relative.': invalid JSON: '.$exception->getMessage();

                continue;
            }
            $value = $kind === 'module' ? ($document->extra->edufy ?? null) : $document;
            $path = $kind === 'module' ? '$.extra.edufy' : '$';
            foreach (validateJsonSchema($value, $schema, $path) as $error) {
                $errors[] = 'W11 '.$relative.' '.$error;
            }
        }
    }

    return $errors;
}

function encodeJson(mixed $data, int $indent = 4): string
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if ($indent !== 4) {
        $json = preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 4) * $indent), $json);
    }

    return $json."\n";
}

function writeJson(string $path, mixed $data, int $indent = 4): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, encodeJson($data, $indent));
}

function kebab(string $name): string
{
    return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $name));
}

/** Composer's lock content-hash (Composer\Package\Locker::getContentHash). */
function composerContentHash(string $composerJsonContents): string
{
    $content = json_decode($composerJsonContents, true, 512, JSON_THROW_ON_ERROR);
    $relevantKeys = ['name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide', 'minimum-stability', 'prefer-stable', 'repositories', 'extra'];
    $relevant = [];
    foreach (array_intersect($relevantKeys, array_keys($content)) as $key) {
        $relevant[$key] = $content[$key];
    }
    if (isset($content['config']['platform'])) {
        $relevant['config']['platform'] = $content['config']['platform'];
    }
    ksort($relevant);

    return md5((string) json_encode($relevant));
}

/**
 * Module packages: modules/<service>/<Module>/composer.json.
 *
 * @return array<string, array{name: string, service: string, module: string, dir: string, composer: array<mixed>}> keyed by module name
 */
function modules(): array
{
    $out = [];
    foreach (glob(root().'/modules/*/*/composer.json') ?: [] as $file) {
        $dir = dirname($file);
        $rel = substr($dir, strlen(root()) + 1);
        [, $service, $module] = explode('/', $rel);
        $composer = readJson($file);
        $out[$module] = ['name' => (string) ($composer['name'] ?? ''), 'service' => $service, 'module' => $module, 'dir' => $rel, 'composer' => $composer];
    }
    ksort($out);

    return $out;
}

/** @return array<string, array{name: string, dir: string, composer: array<mixed>}> keyed by package name */
function chassis(): array
{
    $out = [];
    foreach (glob(root().'/packages/*/composer.json') ?: [] as $file) {
        $composer = readJson($file);
        $out[(string) $composer['name']] = ['name' => (string) $composer['name'], 'dir' => substr(dirname($file), strlen(root()) + 1), 'composer' => $composer];
    }
    ksort($out);

    return $out;
}

/**
 * Pinned private packages (architecture/manifests/private-packages.json): package name => checkout subdir + consumers.
 *
 * @return array<string, array{id: string, name: string, path: string, commit: string, consumers: list<string>}>
 */
function privatePackages(): array
{
    $manifest = readJson(root().'/architecture/manifests/private-packages.json');
    $out = [];
    foreach ($manifest['repositories'] as $repo) {
        foreach ($repo['packages'] as $package) {
            $out[$package['name']] = [
                'id' => $repo['id'],
                'name' => $package['name'],
                'path' => rtrim($manifest['checkout_root'], '/').'/'.$repo['id'].'/'.$package['subdir'],
                'commit' => $repo['commit'],
                'consumers' => $repo['consumers'],
                'providers_deferred' => $package['providers_deferred'] ?? [],
            ];
        }
    }

    return $out;
}

/** @return array<string, array<mixed>> service id => service.json */
function services(): array
{
    $out = [];
    foreach (glob(root().'/apps/*/service.json') ?: [] as $file) {
        $data = readJson($file);
        $out[(string) $data['id']] = $data;
    }
    ksort($out);

    return $out;
}

/** Topological order of a service's modules by extra.edufy.depends_on (same-service edges), stable by name. */
function orderModules(array $names, array $modules): array
{
    sort($names);
    $ordered = [];
    $visiting = [];
    $visit = static function (string $name) use (&$visit, &$ordered, &$visiting, $names, $modules): void {
        if (in_array($name, $ordered, true)) {
            return;
        }
        if (isset($visiting[$name])) {
            throw new \RuntimeException("module dependency cycle at {$name}");
        }
        $visiting[$name] = true;
        foreach ($modules[$name]['composer']['extra']['edufy']['depends_on'] ?? [] as $dependency) {
            if (in_array($dependency, $names, true)) {
                $visit($dependency);
            }
        }
        unset($visiting[$name]);
        $ordered[] = $name;
    };
    foreach ($names as $name) {
        $visit($name);
    }

    return $ordered;
}

/** Path-repository version used for every internal package: independent of the Git branch (standard §4). */
const INTERNAL_VERSION = 'dev-main';

/**
 * Minimal argv parser (options may follow positionals, unlike getopt()).
 *
 * @return array{0: list<string>, 1: array<string, string|true>}
 */
function parseArgs(array $argv): array
{
    $positional = [];
    $options = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $pair = explode('=', substr($arg, 2), 2);
            $options[$pair[0]] = $pair[1] ?? true;
        } else {
            $positional[] = $arg;
        }
    }

    return [$positional, $options];
}

/**
 * Free space on the filesystem of $path in GiB (the repository and, on the shared box, the Docker root share one
 * overlay; Docker on vfs stores every image layer as a full copy, ≈6 GiB per service image).
 */
function freeDiskGiB(string $path): float
{
    $free = @disk_free_space($path);
    if ($free === false) {
        throw new \RuntimeException("cannot read free space of {$path}");
    }

    return $free / 1024 ** 3;
}

/**
 * Minimum free space before disk-heavy work (image builds, Composer installs, test runs): EDUFY_MIN_FREE_GB, default 15.
 */
function minFreeGiB(): int
{
    $env = getenv('EDUFY_MIN_FREE_GB');
    if ($env === false || $env === '') {
        return 15;
    }
    if (preg_match('/^[0-9]+$/D', $env) !== 1) {
        fail("EDUFY_MIN_FREE_GB must be a non-negative integer, got '{$env}'", 64);
    }

    return (int) $env;
}

/**
 * Preflight: refuse to start $what when less than minFreeGiB() is free. A run that hits "No space left on device"
 * halfway leaves partial images, locks and refs behind; failing before it starts leaves nothing.
 */
function requireFreeDisk(string $what): void
{
    $free = freeDiskGiB(root());
    $min = minFreeGiB();
    if ($free < $min) {
        fail(sprintf('%s: only %.1f GiB free, %d GiB required (EDUFY_MIN_FREE_GB). Run tools/bin/doctor prune, then retry.', $what, $free, $min), 75);
    }
}
