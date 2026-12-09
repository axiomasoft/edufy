<?php

declare(strict_types=1);

/**
 * Shared helpers for tools/bin/{workspace,new-service,new-module,isolation,image} (ADR-006, Service_Monorepo_Standard).
 * Pure PHP (no Composer autoload) so the tools run before any vendor exists.
 */

namespace EdufyTools;

const SERVICE_ID = '/^[a-z][a-z0-9]*$/D';
const MODULE_NAME = '/^[A-Z][A-Za-z0-9]*$/D';

function productionEnv(string $name, ?string $default = null): string
{
    return '${'.$name.($default === null ? ':?Set '.$name : ':-'.$default).'}';
}

/** @return array<string, string> Service-scoped wire settings and their Compose interpolation expressions. */
function productionWireSettings(string $id, array $manifest): array
{
    $owners = [];
    foreach ($manifest['consumes']['http'] as $operation) {
        $owners[] = explode('.', $operation, 2)[0];
    }
    if ($id === 'student') {
        // The workspace relays in config/student.php use AI HTTP routes outside the Wire catalog.
        $owners[] = 'ai';
    }
    $owners = array_unique($owners);
    sort($owners, SORT_STRING);

    $settings = [];
    if ($id === 'government') {
        $settings['GOVERNMENT_AI_CREDENTIAL_SHA256'] = productionEnv('GOVERNMENT_AI_CREDENTIAL_SHA256', '');
    }
    if (in_array($id, ['government', 'identity'], true)) {
        $name = strtoupper($id).'_SCHOOL_CREDENTIAL_SHA256';
        $settings[$name] = productionEnv($name, '');
    }
    if ($id === 'platform') {
        // Platform's wire config authenticates ACK directory readers by hash.
        foreach (['AI', 'SCHOOL', 'GOVERNMENT', 'NOTIFICATIONS', 'COMMUNITY'] as $reader) {
            $name = 'PLATFORM_'.$reader.'_ACK_DIRECTORY_CREDENTIAL_SHA256';
            $settings[$name] = productionEnv($name, '');
        }
    }
    $caller = strtoupper($id).($id === 'files' ? '_WIRE' : '');
    $credential = $manifest['kind'] === 'bff' ? '_SERVICE_CREDENTIAL' : '_CREDENTIAL';
    foreach ($owners as $owner) {
        $prefix = $caller.'_'.strtoupper($owner);
        foreach ([$prefix.'_URL', $prefix.$credential] as $name) {
            $settings[$name] = productionEnv($name, '');
        }
        if ($id === 'community' && $owner === 'content') {
            foreach (['MESSENGER_CONTENT_URL', 'MESSENGER_CONTENT_CREDENTIAL'] as $name) {
                $settings[$name] = productionEnv($name, '');
            }
        }
        if ($owner === 'platform' && in_array('platform.lifecycle_school_directory.read', $manifest['consumes']['http'], true)) {
            $settings[$prefix.'_ACK_DIRECTORY_URL'] = productionEnv($prefix.'_ACK_DIRECTORY_URL', productionEnv($prefix.'_URL', ''));
            $settings[$prefix.'_ACK_DIRECTORY_CREDENTIAL'] = productionEnv($prefix.'_ACK_DIRECTORY_CREDENTIAL', '');
        }
    }

    return $settings;
}

/** Container target name to owner-scoped host filename. */
function productionSecretFiles(array $manifest): array
{
    $files = ['app_key' => 'APP_KEY', 'wire.json' => 'wire.json'];
    if ($manifest['kind'] === 'owner') {
        $files['db_password'] = 'DB_PASSWORD';
    }

    return $files;
}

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
    // Inspect every schema node, including optional properties and items of an empty array.
    // Property names and enum values are user data, not schema keywords.
    $errors = jsonSchemaVocabularyErrors($schema);

    return $errors !== [] ? $errors : validateJsonSchemaValue($value, $schema, $path);
}

/** @return list<string> */
function jsonSchemaVocabularyErrors(mixed $schema, string $path = '$schema'): array
{
    if (is_bool($schema)) {
        return [];
    }
    if (! is_array($schema) && ! $schema instanceof \stdClass) {
        return [$path.': expected schema object or boolean'];
    }
    $schema = (array) $schema;
    $supported = ['$schema', '$comment', 'title', 'description', 'type', 'enum', 'pattern',
        'required', 'properties', 'additionalProperties', 'items', 'minItems', 'uniqueItems',
        'const', 'minLength', 'allOf', 'if', 'then', 'contains'];
    $errors = [];
    foreach ($schema as $keyword => $definition) {
        if (! in_array($keyword, $supported, true)) {
            $errors[] = $path.': unsupported JSON Schema keyword '.$keyword;
        } elseif ($keyword === 'properties') {
            foreach ((array) $definition as $name => $propertySchema) {
                $errors = [...$errors, ...jsonSchemaVocabularyErrors($propertySchema, $path.'.properties.'.$name)];
            }
        } elseif ($keyword === 'allOf') {
            foreach ((array) $definition as $index => $subschema) {
                $errors = [...$errors, ...jsonSchemaVocabularyErrors($subschema, $path.'.allOf['.$index.']')];
            }
        } elseif (in_array($keyword, ['items', 'additionalProperties', 'if', 'then', 'contains'], true)) {
            $errors = [...$errors, ...jsonSchemaVocabularyErrors($definition, $path.'.'.$keyword)];
        } elseif ($keyword === 'pattern' && (! is_string($definition) || @preg_match('~'.str_replace('~', '\\~', $definition).'~uD', '') === false)) {
            $errors[] = $path.'.pattern: invalid regular expression';
        }
    }

    return $errors;
}

/** @return list<string> */
function validateJsonSchemaValue(mixed $value, array|\stdClass|bool $schema, string $path): array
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
    if (array_key_exists('const', $schema) && ! jsonSchemaValuesEqual($value, $schema['const'])) {
        $errors[] = $path.': value does not match const';
    }
    foreach ($schema['allOf'] ?? [] as $subschema) {
        $errors = [...$errors, ...validateJsonSchemaValue($value, $subschema, $path)];
    }
    if (isset($schema['if'], $schema['then']) && validateJsonSchemaValue($value, $schema['if'], $path) === []) {
        $errors = [...$errors, ...validateJsonSchemaValue($value, $schema['then'], $path)];
    }
    if (isset($schema['enum'])) {
        $matches = false;
        foreach ($schema['enum'] as $candidate) {
            $matches = $matches || jsonSchemaValuesEqual($value, $candidate);
        }
        if (! $matches) {
            $errors[] = $path.': value is not in enum';
        }
    }
    if (is_string($value) && isset($schema['pattern']) && preg_match('~'.str_replace('~', '\\~', $schema['pattern']).'~uD', $value) !== 1) {
        $errors[] = $path.': string does not match pattern '.$schema['pattern'];
    }
    if (is_string($value) && isset($schema['minLength']) && preg_match_all('/./us', $value) < $schema['minLength']) {
        $errors[] = $path.': expected at least '.$schema['minLength'].' characters';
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
                $errors = [...$errors, ...validateJsonSchemaValue($property, $properties[$name], $path.'.'.$name)];
            } elseif (($schema['additionalProperties'] ?? true) === false) {
                $errors[] = $path.'.'.$name.': additional property is not allowed';
            } elseif (is_array($schema['additionalProperties'] ?? null) || ($schema['additionalProperties'] ?? null) instanceof \stdClass) {
                $errors = [...$errors, ...validateJsonSchemaValue($property, $schema['additionalProperties'], $path.'.'.$name)];
            }
        }
    }
    if (is_array($value)) {
        if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
            $errors[] = $path.': expected at least '.$schema['minItems'].' items';
        }
        if (isset($schema['contains'])) {
            $matches = false;
            foreach ($value as $item) {
                $matches = $matches || validateJsonSchemaValue($item, $schema['contains'], $path) === [];
            }
            if (! $matches) {
                $errors[] = $path.': no item matches contains';
            }
        }
        foreach ($value as $index => $item) {
            if (isset($schema['items'])) {
                $errors = [...$errors, ...validateJsonSchemaValue($item, $schema['items'], $path.'['.$index.']')];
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

/**
 * Schema and JSON errors only. Notification-catalog ownership is separate: a red catalog must not hide W1.
 *
 * @return array{errors: list<string>, catalogs: array<string, \stdClass>}
 */
function manifestDocumentSchemaErrors(string $root): array
{
    $errors = [];
    $notificationCatalogs = [];
    // Release data is validated before generators or consumers use it.
    foreach (['service' => 'apps/*/service.json', 'module' => 'modules/*/*/composer.json',
        'platform-settings-catalog' => 'contracts/*/platform/v1/settings.json',
        'platform-lifecycle-catalog' => 'contracts/*/platform/v1/lifecycle.json',
        'notification-categories' => 'contracts/*/notifications/v1/categories.json'] as $kind => $pattern) {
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
        $schemaErrors = jsonSchemaVocabularyErrors($schema);
        if ($schemaErrors !== []) {
            foreach ($schemaErrors as $error) {
                $errors[] = 'W11 '.$schemaPath.' '.$error;
            }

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
            if (str_starts_with($kind, 'platform-') && isset($document->service) && $document->service !== explode('/', $relative)[1]) {
                $errors[] = 'W11 '.$relative.' $.service: must equal the owning contracts/<service> directory';
            }
            if ($kind === 'notification-categories') {
                if (isset($document->producer) && $document->producer !== explode('/', $relative)[1]) {
                    $errors[] = 'W11 '.$relative.' $.producer: must equal the owning contracts/<service> directory';
                }
                $notificationCatalogs[$relative] = $document;
            }
        }
    }

    return ['errors' => $errors, 'catalogs' => $notificationCatalogs];
}

/** @return list<string> */
function platformCatalogParityErrors(string $root): array
{
    // During the catalog cutover, schema validity alone cannot prove that defaults and floors were preserved.
    $extractor = $root.'/tools/bin/platform-catalogs';
    if (! is_file($extractor)) {
        return [];
    }
    $output = [];
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($extractor).' --check 2>&1', $output, $status);
    if ($status !== 0) {
        return ['W11 platform settings catalog parity: '.implode(' | ', $output)];
    }

    return [];
}

/** @return list<string> W11 schema, JSON, catalog-ownership and platform-parity errors. */
function manifestSchemaErrors(string $root): array
{
    $parsed = manifestDocumentSchemaErrors($root);
    if ($parsed['errors'] !== []) {
        return $parsed['errors'];
    }
    $errors = notificationCatalogOwnershipErrors($root, $parsed['catalogs']);
    if ($errors !== []) {
        return $errors;
    }

    return platformCatalogParityErrors($root);
}

/** @param array<string, \stdClass> $catalogs @return list<string> */
function notificationCatalogOwnershipErrors(string $root, array $catalogs): array
{
    $errors = [];
    $modules = [];
    foreach (glob($root.'/modules/*/*/composer.json') ?: [] as $file) {
        $module = readJson($file)['extra']['edufy'];
        $modules[$module['short']] = $module['service'];
        // Until retirement every legacy producer must ship its release data, including absent files.
        if (is_file(dirname($file).'/src/Infrastructure/Notifications/RegisterCategories.php')
            && ! isset($catalogs['contracts/'.$module['service'].'/notifications/v1/categories.json'])) {
            $errors[] = 'W11 notification catalog missing for producer '.$module['service'];
        }
    }
    $keys = [];
    $producers = array_fill_keys(array_map(static fn (\stdClass $document): string => $document->producer, $catalogs), true);
    foreach ($catalogs as $relative => $document) {
        foreach ($document->categories as $index => $entry) {
            $path = 'W11 '.$relative.' $.categories['.$index.']';
            if (($modules[$entry->module_short] ?? null) !== $document->producer) {
                $errors[] = $path.'.module_short: must belong to the declared producer';
            }
            foreach ($entry->additional_intent_producers ?? [] as $producer) {
                if ($producer === $document->producer || ! isset($producers[$producer])) {
                    $errors[] = $path.'.additional_intent_producers: must name another service with a release catalog';
                }
            }
            if (isset($keys[$entry->key])) {
                $errors[] = $path.'.key: duplicate notification category '.$entry->key;
            }
            $keys[$entry->key] = $entry;
        }
    }
    if ($catalogs !== [] && (! isset($keys['moderation_crisis']) || $keys['moderation_crisis']->module_short !== 'moderation'
        || ! $keys['moderation_crisis']->is_crisis_floor)) {
        $errors[] = 'W11 notification catalogs: mandatory moderation_crisis floor must belong to moderation';
    }

    return array_values(array_unique($errors));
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

/** Index the effective version and consumer policy of each Composer package. */
function privatePackages(): array
{
    $manifest = readJson(root().'/architecture/manifests/private-packages.json');
    $pins = [];
    foreach ($manifest['repositories'] as $repo) {
        foreach ($repo['packages'] as $package) {
            $name = $package['name'];
            if (array_key_exists('version', $package) && (! is_string($package['version']) || ! preg_match('/^\d+\.\d+\.\d+$/D', $package['version']))) {
                throw new \RuntimeException("private-packages.json: invalid version for {$name}");
            }
            $consumers = array_key_exists('consumers', $package) ? $package['consumers'] : $repo['consumers'];
            if (! is_array($consumers) || ! array_is_list($consumers)
                || array_filter($consumers, static fn ($id): bool => ! is_string($id) || ! in_array($id, $repo['consumers'], true)) !== []) {
                throw new \RuntimeException("private-packages.json: invalid consumers for {$name}");
            }
            if (isset($pins[$name])) {
                throw new \RuntimeException("private-packages.json: duplicate package {$name}");
            }
            $pins[$name] = [
                'path' => rtrim($manifest['checkout_root'], '/').'/'.$repo['id'].'/'.$package['subdir'],
                'version' => $package['version'] ?? INTERNAL_VERSION, 'consumers' => $consumers, 'providers_deferred' => $package['providers_deferred'] ?? [],
            ];
        }
    }

    return $pins;
}

/** Follow Composer require edges from the app's chassis and modules, including private-to-private edges. */
function servicePrivateClosure(string $id, array $service, array $modules, array $chassis, array $pins, array $appRequirements): array
{
    $pending = array_keys($appRequirements);
    foreach ($service['modules'] as $module) {
        $composer = $modules[$module]['composer'] ?? [];
        // Module production requirements and their external test dependencies are promoted to the app root.
        array_push($pending, ...array_keys($composer['require'] ?? []));
        array_push($pending, ...array_keys(array_intersect_key($composer['require-dev'] ?? [], $pins)));
    }
    $used = [];
    $visited = [];
    for ($i = 0; $i < count($pending); $i++) {
        $name = $pending[$i];
        if (isset($visited[$name])) {
            continue;
        }
        $visited[$name] = true;
        if (isset($pins[$name])) {
            $package = $pins[$name];
            if (! in_array($id, $package['consumers'], true)) {
                throw new \RuntimeException("{$name} is not pinned for consumer '{$id}' in architecture/manifests/private-packages.json");
            }
            $composer = readJson(root().'/'.$package['path'].'/composer.json');
            if (($composer['name'] ?? null) !== $name) {
                throw new \RuntimeException("{$package['path']}/composer.json must declare {$name}");
            }
            $used[$name] = $package;
        } elseif (isset($chassis[$name])) {
            $composer = $chassis[$name]['composer'];
        } else {
            continue;
        }
        array_push($pending, ...array_keys($composer['require'] ?? []));
    }
    ksort($used);

    return $used;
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

/** Recursively sorted workspace-relative files; absent optional module directories are empty. */
function contextFiles(string $root, string $directory, ?string $suffix = null): array
{
    if (! is_dir($root.'/'.$directory)) {
        return [];
    }
    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && ($suffix === null || str_ends_with($file->getFilename(), $suffix))) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($files, SORT_STRING);

    return $files;
}

/** Stable object keys, preserving list order and the distinction between {} and []. */
function contextSorted(mixed $value): mixed
{
    if ($value instanceof \stdClass) {
        $properties = get_object_vars($value);
        ksort($properties, SORT_STRING);
        foreach ($properties as &$property) {
            $property = contextSorted($property);
        }

        return (object) $properties;
    }
    if (is_array($value)) {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(__NAMESPACE__.'\\contextSorted', $value);
    }

    return $value;
}

function contextJson(mixed $value): string
{
    return encodeJson(contextSorted($value), 2);
}

/** @return list<string> */
function contextStrings(array $values): array
{
    $values = array_values(array_unique($values));
    sort($values, SORT_STRING);

    return $values;
}

/** Literal operation registrations, ignoring comments, strings containing PHP, and container class bindings. */
function contextHandlers(string $root, string $directory): array
{
    $handlers = [];
    foreach (contextFiles($root, $directory, '.php') as $file) {
        $tokens = array_values(array_filter(token_get_all((string) file_get_contents($root.'/'.$file)),
            static fn (mixed $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $index => $token) {
            $operator = $tokens[$index - 1] ?? null;
            $literal = $tokens[$index + 2] ?? null;
            if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'bind'
                && is_array($operator) && in_array($operator[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
                && ($tokens[$index + 1] ?? null) === '(' && is_array($literal) && $literal[0] === T_CONSTANT_ENCAPSED_STRING) {
                $operation = substr($literal[1], 1, -1);
                if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $operation) === 1) {
                    $handlers[] = $operation;
                }
            }
        }
    }

    return contextStrings($handlers);
}

/** @return array<string, array{owner: string, catalog: string, operation: array}> */
function contextOperations(string $root): array
{
    $operations = [];
    foreach (glob($root.'/contracts/*/http/v1/operations.json') ?: [] as $path) {
        $catalog = readJson($path);
        foreach ($catalog['operations'] as $operation) {
            $operations[$operation['id']] = ['owner' => $catalog['owner'],
                'catalog' => substr($path, strlen($root) + 1), 'operation' => $operation];
        }
    }
    ksort($operations, SORT_STRING);

    return $operations;
}

/**
 * @param  list<array<string, mixed>>  $records
 * @param  array<string, mixed>  $ownershipDoc
 * @return array<string, list<string>> Sorted unique table names by module.
 */
function resolveModuleOwnedTables(array $records, array $ownershipDoc): array
{
    $byModule = [];
    $moduleService = [];
    $notOwned = [];
    foreach ($records as $record) {
        $module = $record['name'];
        $byModule[$module] = [];
        $moduleService[$module] = $record['service'];
        $notOwned[$module] = array_fill_keys($record['not_owned'] ?? [], true);
    }

    $assigned = [];
    $excludedTables = [];
    foreach ($ownershipDoc['objects'] ?? [] as $object) {
        if (($object['kind'] ?? null) !== 'table') {
            continue;
        }
        $table = $object['name'] ?? null;
        $service = $object['owner_service'] ?? null;
        if (($object['technical_carrier'] ?? false) === true || in_array($service, ['runtime', 'integration'], true)) {
            if (is_string($table)) {
                $excludedTables[$table] = true;
            }

            continue;
        }
        if (! is_string($table) || $table === '') {
            throw new \RuntimeException('ownership: table object without a name');
        }
        $module = $object['owner_module'] ?? null;
        if (! is_string($module) || ! isset($moduleService[$module])) {
            throw new \RuntimeException("ownership: table {$table} has missing or unknown owner_module ".json_encode($module));
        }
        if ($service !== $moduleService[$module]) {
            throw new \RuntimeException("ownership: table {$table} owner_service mismatch for module {$module}");
        }
        if (isset($notOwned[$module][$table])) {
            throw new \RuntimeException("ownership: table {$table} has owner_module {$module} and appears in {$module}.not_owned");
        }
        if (isset($assigned[$table]) && $assigned[$table] !== $module) {
            throw new \RuntimeException("ownership: ambiguous table {$table} claimed by {$assigned[$table]} and {$module}");
        }
        $assigned[$table] = $module;
    }

    foreach ($records as $record) {
        $module = $record['name'];
        foreach ($record['owns_tables'] ?? [] as $table) {
            if (isset($excludedTables[$table])) {
                continue;
            }
            if (isset($assigned[$table]) && $assigned[$table] !== $module) {
                throw new \RuntimeException("ownership: modules.json owns_tables conflict on {$table}: {$module} vs {$assigned[$table]}");
            }
            $assigned[$table] = $module;
        }
    }

    // Prefixes validate explicit assignments. They do not add table owners.
    foreach ($records as $record) {
        $module = $record['name'];
        foreach ($record['owns_prefixes'] ?? [] as $prefix) {
            foreach ($assigned as $table => $owner) {
                if ($owner !== $module && str_starts_with((string) $table, $prefix) && ! isset($notOwned[$module][$table])) {
                    throw new \RuntimeException(
                        "ownership: prefix discrepancy on {$table} (prefix '{$prefix}' of {$module}, owned by {$owner}); declare in {$module}.not_owned"
                    );
                }
            }
        }
    }

    foreach ($assigned as $table => $module) {
        $byModule[$module][] = (string) $table;
    }
    ksort($byModule, SORT_STRING);

    return array_map(__NAMESPACE__.'\\contextStrings', $byModule);
}

/** Derived graph and module cards. Only existing manifests, module sources and contract ports supply facts. */
function contextArtifacts(string $root, array $services, array $modules, array $records): array
{
    $ownershipPath = $root.'/architecture/manifests/data-ownership.json';
    $ownershipDoc = is_file($ownershipPath) ? readJson($ownershipPath) : ['objects' => []];
    $resolvedTables = resolveModuleOwnedTables($records, $ownershipDoc);
    $operations = contextOperations($root);
    $providers = ['http' => [], 'events' => []];
    foreach ($services as $id => $service) {
        foreach (['http', 'events'] as $kind) {
            foreach ($service['provides'][$kind] ?? [] as $name) {
                $providers[$kind][$name] = $id;
            }
        }
    }
    $graph = ['services' => [], 'edges' => [], 'modules' => []];
    foreach ($services as $id => $service) {
        $node = ['modules' => contextStrings($service['modules']), 'provides' => [], 'consumes' => []];
        foreach (['http', 'events'] as $kind) {
            $node['provides'][$kind] = contextStrings($service['provides'][$kind] ?? []);
            $consumes = [];
            foreach ($service['consumes'][$kind] ?? [] as $name) {
                $owner = $providers[$kind][$name] ?? null;
                if ($owner === null) {
                    throw new \RuntimeException("context: {$id} consumes {$kind} {$name} without a provider");
                }
                $consumes[$owner][] = $name;
            }
            ksort($consumes, SORT_STRING);
            foreach ($consumes as $owner => &$names) {
                $names = contextStrings($names);
                $graph['edges'][] = ['from' => $id, 'to' => $owner, 'kind' => $kind === 'http' ? 'http' : 'event', 'count' => count($names)];
            }
            unset($names);
            $node['consumes'][$kind] = (object) $consumes;
        }
        $graph['services'][$id] = $node;
    }
    usort($graph['edges'], static fn (array $a, array $b): int => [$a['from'], $a['to'], $a['kind']] <=> [$b['from'], $b['to'], $b['kind']]);
    $byPackage = [];
    foreach ($modules as $name => $module) {
        $byPackage[$module['name']] = $name;
    }
    $remote = [];
    foreach ($operations as $id => $record) {
        foreach ($record['operation']['ports'] ?? [] as $port) {
            if ($port['consumer_service'] !== $record['owner']) {
                $edge = ['owner' => $record['owner'], 'operation' => $id, 'port' => $port['port'], 'method' => $port['method']];
                $remote[$port['consumer_module']][contextJson($edge)] = $edge;
            }
        }
    }
    $cards = [];
    foreach ($records as $record) {
        $name = $record['name'];
        $module = $modules[$name];
        $local = [];
        foreach (array_keys($module['composer']['require'] ?? []) as $package) {
            $dependency = $byPackage[$package] ?? null;
            if ($dependency !== null && $modules[$dependency]['service'] === $module['service']) {
                $local[] = $dependency;
            }
        }
        $ports = array_values($remote[$name] ?? []);
        usort($ports, static fn (array $a, array $b): int => [$a['owner'], $a['operation'], $a['port'], $a['method']] <=> [$b['owner'], $b['operation'], $b['port'], $b['method']]);
        $graph['modules'][$name] = ['service' => $module['service'], 'local' => contextStrings($local), 'remote' => $ports];
        $tests = [];
        foreach (['Unit', 'Feature', 'Integration'] as $suite) {
            $tests[$suite] = count(contextFiles($root, $module['dir'].'/tests/'.$suite));
        }
        $cards[$name] = ['module' => $name, 'service' => $module['service'], 'namespace' => $record['namespace'],
            'path' => $record['path'], 'provider' => $record['provider'], 'owns_tables' => $resolvedTables[$name] ?? [],
            'handlers' => contextHandlers($root, $record['path']), 'consumes_http' => $ports,
            'events_produced' => contextStrings(array_values(array_filter($services[$module['service']]['provides']['events'] ?? [],
                static fn (string $event): bool => str_starts_with($event, $record['module_short'].'.')))),
            'tests' => $tests, 'passport' => $record['passport']];
    }
    $graph['services'] = (object) $graph['services'];
    $graph['modules'] = (object) $graph['modules'];
    ksort($cards, SORT_STRING);

    return ['dependencies' => $graph, 'modules' => $cards];
}

const PASSPORT_SECTIONS = ['Purpose', 'Ubiquitous language', 'Owner', 'Aggregates', 'Invariants', 'Owned data', 'Public commands',
    'Public queries', 'Published events', 'Consumed contracts', 'Authorization', 'Failure modes', 'Entry points', 'Tests', 'ADRs',
    'Non-goals', 'Open risks'];
const PASSPORT_BLOCK_BEGIN = '<!-- generated:contracts -->';
const PASSPORT_BLOCK_END = '<!-- /generated:contracts -->';
const PASSPORT_NO_DATA = "—\n\nнет данных на 2026-10-28";

/**
 * The generated:contracts block of a module passport: Public commands, Public queries, Published events and
 * Consumed contracts, rendered only from the module card (architecture/generated/modules/<Module>.json) and the
 * operation kind (command|query) of its handlers in contracts/<owner>/http/v1/operations.json.
 *
 * @param  array<string, array{owner: string, catalog: string, operation: array}>  $operations
 */
function passportContractsBlock(array $card, array $operations): string
{
    $commands = [];
    $queries = [];
    foreach ($card['handlers'] ?? [] as $id) {
        $kind = $operations[$id]['operation']['kind'] ?? null;
        if ($kind === 'command') {
            $commands[] = "- `{$id}`";
        } elseif ($kind === 'query') {
            $queries[] = "- `{$id}`";
        } else {
            throw new \RuntimeException("passport: handler {$id} of {$card['module']} has no command|query kind in contracts/*/http/v1/operations.json");
        }
    }
    $events = array_map(static fn (string $event): string => "- `{$event}`", $card['events_produced'] ?? []);
    $consumed = array_map(static fn (array $edge): string => "- `{$edge['operation']}` (`{$edge['owner']}`): `{$edge['port']}::{$edge['method']}`",
        $card['consumes_http'] ?? []);
    $sections = ['Public commands' => $commands, 'Public queries' => $queries, 'Published events' => $events, 'Consumed contracts' => $consumed];
    $parts = [];
    foreach ($sections as $title => $lines) {
        $parts[] = "## {$title}\n\n".($lines === [] ? PASSPORT_NO_DATA : implode("\n", $lines))."\n";
    }

    return PASSPORT_BLOCK_BEGIN."\n".implode("\n", $parts).PASSPORT_BLOCK_END;
}

/** Passport skeleton shared by tools/bin/new-module: 17 sections, the generated block taken from the (empty) card. */
function passportTemplate(string $name, string $short, string $service, string $displayName, array $card = []): string
{
    $card += ['module' => $name, 'handlers' => [], 'events_produced' => [], 'consumes_http' => [], 'owns_tables' => []];
    $body = [
        'Purpose' => "TODO: ответственность модуля в сервисе `{$service}`.",
        'Ubiquitous language' => PASSPORT_NO_DATA,
        'Owner' => "`{$service}` — {$displayName}",
        'Aggregates' => PASSPORT_NO_DATA,
        'Invariants' => PASSPORT_NO_DATA,
        'Owned data' => passportOwnedData('', $card['owns_tables']),
    ];
    $tail = [
        'Authorization' => PASSPORT_NO_DATA,
        'Failure modes' => PASSPORT_NO_DATA,
        'Entry points' => "`modules/{$service}/{$name}/src/Contracts/` — пока пусто. Другие сервисы — только через `contracts/{$service}`.",
        'Tests' => "Run `tools/bin/suite {$service} {$name} <unit|application|integration>`.",
        'ADRs' => PASSPORT_NO_DATA,
        'Non-goals' => PASSPORT_NO_DATA,
        'Open risks' => PASSPORT_NO_DATA,
    ];
    $out = "# {$name} — паспорт модуля\n\n**Registry:** `{$name}` · `{$short}` · `{$name}\\` · `modules/{$service}/{$name}/src/`\n\n**Registry dependencies:** —\n\n";
    foreach ($body as $title => $text) {
        $out .= "## {$title}\n\n{$text}\n\n";
    }
    $out .= passportContractsBlock($card, [])."\n\n";
    foreach ($tail as $title => $text) {
        $out .= "## {$title}\n\n{$text}\n\n";
    }

    return rtrim($out)."\n";
}

/** Owned data: the hand-written text, then the owns_tables of the module card. */
function passportOwnedData(string $text, array $tables): string
{
    $list = $tables === [] ? '' : 'Таблицы (owns_tables карточки модуля): '.implode(', ', array_map(static fn (string $t): string => "`{$t}`", $tables)).'.';
    $text = trim($text);
    $joined = trim($text.($text !== '' && $list !== '' ? "\n\n" : '').$list);

    return $joined === '' ? PASSPORT_NO_DATA : $joined;
}

/** Current passport with its generated block replaced (null block position: the file is returned unchanged). */
function passportSync(string $root, array $card, array $operations, array $services): string
{
    $path = $root.'/'.$card['passport'];
    $block = passportContractsBlock($card, $operations);
    if (! is_file($path)) {
        return passportTemplate($card['module'], strtolower($card['module']), $card['service'], (string) ($services[$card['service']]['display_name'] ?? $card['service']), $card);
    }
    $current = (string) file_get_contents($path);
    $begin = strpos($current, PASSPORT_BLOCK_BEGIN);
    $end = strpos($current, PASSPORT_BLOCK_END);
    if ($begin === false || $end === false || $end < $begin) {
        return $current;
    }

    return substr($current, 0, $begin).$block.substr($current, $end + strlen(PASSPORT_BLOCK_END));
}

/** @return list<string> structural errors of a passport: the 17 `## ` headings in order and one generated block */
function passportErrors(string $root, array $records): array
{
    $errors = [];
    foreach ($records as $record) {
        $path = $record['passport'];
        $text = is_file($root.'/'.$path) ? (string) file_get_contents($root.'/'.$path) : '';
        preg_match_all('/^## (.+?)\s*$/m', $text, $match);
        if ($match[1] !== PASSPORT_SECTIONS) {
            $errors[] = "W8 {$path}: sections must be exactly '## ".implode("', '## ", PASSPORT_SECTIONS)."' in this order";
        }
        if (substr_count($text, PASSPORT_BLOCK_BEGIN) !== 1 || substr_count($text, PASSPORT_BLOCK_END) !== 1
            || strpos($text, PASSPORT_BLOCK_BEGIN) > strpos($text, PASSPORT_BLOCK_END)) {
            $errors[] = "W8 {$path}: exactly one ".PASSPORT_BLOCK_BEGIN.' ... '.PASSPORT_BLOCK_END.' block is required';
        }
    }

    return $errors;
}

/** Extra cards left behind after a module was removed or renamed are also drift. */
function obsoleteContextCards(string $root, array $generated): array
{
    $obsolete = [];
    foreach (glob($root.'/architecture/generated/modules/*.json') ?: [] as $path) {
        $relative = substr($path, strlen($root) + 1);
        if (! array_key_exists($relative, $generated)) {
            $obsolete[] = $relative;
        }
    }

    return $obsolete;
}

/** A failed write must never be reported as a successful generation. */
function writeContextFile(string $path, string $contents): void
{
    if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0777, true) && ! is_dir(dirname($path))) {
        throw new \RuntimeException('cannot create directory '.dirname($path));
    }
    if (@file_put_contents($path, $contents) !== strlen($contents)) {
        throw new \RuntimeException('cannot write '.$path);
    }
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
 * Minimum free space before disk-heavy work (image builds, Composer installs, test runs): EDUFY_MIN_FREE_GB, default 5.
 */
function minFreeGiB(): int
{
    $env = getenv('EDUFY_MIN_FREE_GB');
    if ($env === false || $env === '') {
        return 5;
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
