<?php

declare(strict_types=1);

namespace EdufyTools;

require_once __DIR__.'/workspace.php';
require_once __DIR__.'/ast-facts.php';

const CTX_SLICE_BYTES = 12000;
const CTX_LOCATE_LIMIT = 25;

function ctxJson(array $document): string
{
    return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
}

/** Read the exported facts and retain usable sections even when the document cannot authorize a mutation. */
function ctxReadFacts(
    string $root,
    string $service,
    ?string $contents = null,
    bool $stableSnapshot = false,
    array $sections = AST_FACT_SECTIONS,
): array
{
    $path = $root.'/architecture/generated/ast-facts/'.$service.'.json';
    if ($contents === null && ! is_file($path)) {
        return ['facts' => [], 'valid' => false, 'freshness' => 'missing', 'status' => 'missing',
            'gaps' => [['reason' => 'AST facts missing']]];
    }
    $contents ??= (string) @file_get_contents($path);
    $facts = $sections === AST_FACT_SECTIONS ? json_decode($contents, true) : ctxDecodeSections($contents, [...$sections, 'coverage']);
    $valid = is_array($facts) && ($facts['schema_version'] ?? null) === 'edufy.ast-facts.v1'
        && ($facts['service'] ?? null) === $service;
    $facts = is_array($facts) ? $facts : [];
    $fields = [
        'wire_handlers' => ['resolution'],
        'container_bindings' => ['binding_kind'],
        'table_accesses' => ['kind'],
        'call_edges' => ['from', 'to', 'kind'],
        'capability_uses' => ['caller', 'kind'],
    ];
    foreach ($sections as $section) {
        if (! is_array($facts[$section] ?? null) || ! array_is_list($facts[$section])) {
            $valid = false;
            unset($facts[$section]);
            continue;
        }
        foreach ($facts[$section] as $key => $row) {
            if (! ctxValidFactRow($section, $row, $fields[$section])) {
                $valid = false;
                unset($facts[$section][$key]);
            }
        }
    }
    $coverage = $facts['coverage'] ?? [];
    $status = $coverage['status'] ?? null;
    $gaps = $coverage['gaps'] ?? null;
    $valid = $valid && in_array($status, ['complete', 'partial'], true) && is_array($gaps) && array_is_list($gaps)
        && ($status !== 'complete' || (($coverage['phpstan_exit'] ?? 0) === 0 && ($coverage['general_errors'] ?? []) === []));
    // Facts remain readable when an input is gone.
    $freshness = $valid ? ctxFactsFreshness($root, $service) : 'stale';
    if ($stableSnapshot && $freshness === 'fresh' && $contents !== @file_get_contents($path)) {
        $freshness = 'stale'; // An exporter must not verify a different snapshot than the graph being traversed.
    }
    if (! $valid) {
        $gaps = [['reason' => 'Invalid edufy.ast-facts.v1 document']];
    } elseif ($status === 'partial' && $gaps === []) {
        $gaps = [['reason' => 'AST analyzer reported partial coverage']];
    }

    return ['facts' => $facts, 'valid' => $valid, 'freshness' => $freshness, 'status' => $valid ? $status : 'partial', 'gaps' => $gaps];
}

function ctxFactsFreshness(string $root, string $service): string
{
    $path = $root.'/architecture/generated/ast-facts/'.$service.'.json';
    if (! is_file($path)) {
        return 'missing';
    }
    try {
        $prefix = (string) @file_get_contents($path, length: 8192);
        $end = strpos($prefix, ",\n    \"coverage\":");
        $facts = $end === false ? null : json_decode(substr($prefix, 0, $end).'}', true);
        $facts ??= json_decode((string) @file_get_contents($path), true);
        if (($facts['schema_version'] ?? null) !== 'edufy.ast-facts.v1' || ($facts['service'] ?? null) !== $service) {
            return 'stale';
        }

        foreach (@ctxFactsFingerprints($root, $service) as $key => $digest) {
            if (($facts['fingerprints'][$key] ?? null) !== $digest) {
                return 'stale';
            }
        }
    } catch (\RuntimeException|\JsonException|\TypeError|\ValueError) {
        return 'stale';
    }

    return 'fresh';
}

/** Reproduce the v1 exporter fingerprints using only in-process file hashing. */
function ctxFactsFingerprints(string $root, string $service): array
{
    $manifest = 'apps/'.$service.'/service.json';
    $meta = astFactsManifest($root.'/'.$manifest);
    $sources = [];
    $config = [$manifest, 'tools/phpstan/ast-facts.neon'];
    foreach (glob($root.'/modules/'.$service.'/*/composer.json') ?: [] as $file) {
        $config[] = substr($file, strlen($root) + 1);
    }
    foreach (astFactsSourceRoots($root, buildVendorMirrorMap($root, $meta)) as $dir) {
        foreach (astFactsPhpFiles($root.'/'.$dir) as $path) {
            $sources[substr($path, strlen($root) + 1)] = true;
        }
    }
    $fingerprints = [];
    foreach ([
        'sources_sha256' => array_keys($sources),
        'config_sha256' => $config,
        'vendor_sha256' => ['apps/'.$service.'/composer.lock', 'tools/composer.lock'],
    ] as $key => $paths) {
        $hashes = [];
        foreach ($paths as $relative) {
            $digest = hash_file('sha256', $root.'/'.$relative);
            if ($digest === false) {
                throw new \RuntimeException('Cannot fingerprint '.$relative);
            }
            $hashes[$relative] = $digest;
        }
        $fingerprints[$key] = astFactsDigest($hashes);
    }

    return $fingerprints;
}

function ctxValidFactRow(string $section, mixed $row, array $requiredStrings): bool
{
    if (! is_array($row) || ! is_string($row['file'] ?? null) || ! is_int($row['line'] ?? null)) {
        return false;
    }
    foreach ($requiredStrings as $field) {
        if (! is_string($row[$field] ?? null) || $row[$field] === '') {
            return false;
        }
    }
    if ($section === 'capability_uses') {
        return in_array($row['kind'], ['owner_require', 'unavailable_throw'], true)
            && array_key_exists('capability_id', $row) && ($row['capability_id'] === null || is_string($row['capability_id']));
    }
    if ($section === 'table_accesses') {
        return array_key_exists('table', $row) && ($row['table'] === null || is_string($row['table']))
            && (! isset($row['symbol']) || is_string($row['symbol']));
    }
    if ($section === 'container_bindings') {
        foreach (['concretes', 'live_concretes', 'unavailable_concretes'] as $field) {
            if (! is_array($row[$field] ?? null) || array_filter($row[$field], 'is_string') !== $row[$field]) {
                return false;
            }
        }

        return array_key_exists('abstract', $row) && ($row['abstract'] === null || is_string($row['abstract']));
    }
    if ($section === 'wire_handlers') {
        if (! array_key_exists('operation_id', $row) || ($row['operation_id'] !== null && ! is_string($row['operation_id']))
            || ! is_array($row['slots'] ?? null)) {
            return false;
        }
        foreach ($row['slots'] as $callbacks) {
            if (! is_array($callbacks)) {
                return false;
            }
            foreach ($callbacks as $callback) {
                if (! is_string($callback['class'] ?? null) || ! is_string($callback['method'] ?? null)
                    || ! is_array($callback['wrapped_in'] ?? null)
                    || array_filter($callback['wrapped_in'], 'is_string') !== $callback['wrapped_in']) {
                    return false;
                }
            }
        }
    }

    return true;
}

function ctxServices(string $root): array
{
    $services = [];
    foreach (glob($root.'/apps/*/service.json') ?: [] as $path) {
        $service = readJson($path);
        $services[$service['id']] = $service;
    }

    return $services;
}

function ctxModuleOf(string $file): ?string
{
    $parts = explode('/', $file, 4);

    return $parts[0] === 'modules' ? ($parts[2] ?? null) : null;
}

function ctxClass(string $symbol): string
{
    return explode('::', $symbol, 2)[0];
}

function ctxShortSymbol(string $symbol): string
{
    return substr($symbol, (int) strrpos('\\'.$symbol, '\\'));
}

function ctxWireSlots(array $wire): array
{
    $slots = [];
    foreach ($wire['slots'] ?? [] as $slot => $callbacks) {
        $slots[$slot] = array_map(static fn (array $callback): string => $callback['class'].'::'.$callback['method'], $callbacks);
    }

    return $slots;
}

function ctxConsumers(array $operation): array
{
    return contextStrings(array_map(static fn (array $port): string => $port['consumer_service'].':'.$port['consumer_module'], $operation['ports'] ?? []));
}

function ctxOperationModule(string $root, string $id, array $service, array $wire): ?string
{
    foreach ($wire as $registration) {
        if (($module = ctxModuleOf($registration['file'])) !== null) {
            return $module;
        }
    }
    foreach ($service['modules'] as $module) {
        $card = readJson($root.'/architecture/generated/modules/'.$module.'.json');
        if (in_array($id, $card['handlers'], true)) {
            return $module;
        }
    }

    return null;
}

function ctxLocate(string $root, string $query): array
{
    $term = strtolower(ltrim($query, '\\'));
    $hits = [];
    $services = ctxServices($root);
    $matched = [];
    $missing = [];
    $sections = [];
    $load = static function (string $service, string $section) use ($root, &$sections): array {
        return $sections[$service][$section] ??= ctxFactsSection($root, $service, $section);
    };
    $add = static function (string $kind, string $id, array $row, array $aliases = []) use ($term, &$hits): bool {
        $names = array_map('strtolower', [$id, ...$aliases]);
        $exact = in_array($term, $names, true);
        if (! $exact && ! str_starts_with($names[0], $term) && ! str_starts_with($names[1] ?? $names[0], $term)) {
            return false;
        }
        $hits[] = ['kind' => $kind, 'id' => $id, 'match' => $exact ? 'exact' : 'prefix', ...$row];

        return true;
    };
    $ownershipPath = $root.'/architecture/manifests/data-ownership.json';
    $ownership = (string) file_get_contents($ownershipPath);
    $tableTerm = explode('.', $term, 2)[0];
    $tablePrefix = '~"(?:name|schema)"\s*:\s*"'.preg_quote($tableTerm, '~').'~i';
    $tables = preg_match($tablePrefix, $ownership) === 1 ? json_decode($ownership, true, flags: JSON_THROW_ON_ERROR)['objects'] : [];
    foreach ($tables as $table) {
        if ($table['kind'] !== 'table') {
            continue;
        }
        $id = $table['name'];
        $qualified = ($table['schema'] ?? '').'.'.$id;
        if (! str_starts_with(strtolower($id), $term) && ! str_starts_with(strtolower($qualified), $term)) {
            continue;
        }
        $service = $table['owner_service'];
        $module = $table['owner_module'] ?? null;
        $add('table', $id, [
            'owner_service' => $service, 'owner_module' => $module, 'schema' => $table['schema'] ?? null,
            'migration' => $table['source']['path'] ?? null,
            'next_command' => $module === null ? null : 'php tools/bin/ctx slice '.$module,
        ], [$qualified]);
    }
    foreach (contextOperations($root) as $id => $record) {
        if (! str_starts_with(strtolower($id), $term)) {
            continue;
        }
        $owner = $record['owner'];
        $add('wire_operation', $id, [
            'owner_service' => $owner, 'operation_kind' => $record['operation']['kind'],
            'file' => $record['catalog'],
            'consumers' => ctxConsumers($record['operation']), 'next_command' => 'php tools/bin/ctx slice '.$id,
        ]);
    }
    $namespaces = [];
    foreach (readJson($root.'/architecture/manifests/modules.json')['modules'] as $module) {
        if (isset($module['namespace'])) {
            $namespaces[strtolower($module['namespace'])] = $module;
        }
        $add('module', $module['name'], [
            'owner_service' => $module['service'], 'owner_module' => $module['name'], 'file' => $module['passport'],
            'next_command' => 'php tools/bin/ctx slice '.$module['name'],
        ]);
    }
    uksort($namespaces, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    $events = [];
    foreach ($services as $id => $service) {
        $add('service', $id, [
            'owner_service' => $id, 'modules' => $service['modules'], 'file' => 'apps/'.$id.'/service.json',
            'next_command' => isset($service['modules'][0]) ? 'php tools/bin/ctx slice '.$service['modules'][0] : null,
        ]);
        foreach (['provides' => 'producers', 'consumes' => 'consumers'] as $direction => $field) {
            foreach ($service[$direction]['events'] ?? [] as $event) {
                $events[$event][$field][] = $id;
            }
        }
    }
    foreach ($events as $id => $event) {
        if (! str_starts_with(strtolower($id), $term)) {
            continue;
        }
        $owner = $event['producers'][0] ?? null;
        $module = null;
        foreach ($services[$owner]['modules'] ?? [] as $name) {
            $card = readJson($root.'/architecture/generated/modules/'.$name.'.json');
            if (in_array($id, $card['events_produced'], true)) {
                $module = $name;
                break;
            }
        }
        $add('event', $id, [
            'owner_service' => $owner, 'owner_module' => $module,
            'producers' => $event['producers'] ?? [], 'consumers' => $event['consumers'] ?? [],
            'next_command' => $module === null ? null : 'php tools/bin/ctx slice '.$module,
        ]);
    }

    // Dots belong to catalog IDs. PHP names are shortlisted using AST JSON fields.
    $symbolQuery = ! str_contains($term, '.');
    // Catalog prefixes already fill the result budget. Only exact symbols can displace them.
    $prefixSymbols = count($hits) < CTX_LOCATE_LIMIT;
    $needle = str_replace('\\', '\\\\', $term);
    $symbolLocations = [];
    $symbolOwners = [];
    foreach (array_keys($services) as $service) {
        $path = $root.'/architecture/generated/ast-facts/'.$service.'.json';
        if (! is_file($path)) {
            $missing[] = $service;
            continue;
        }
        if (! $symbolQuery) {
            continue;
        }
        $bytes = (string) file_get_contents($path);
        if (! ctxMayContainSymbol($bytes, $needle, $prefixSymbols)) {
            continue;
        }
        $symbols = ctxMatchingSymbols(ctxSymbolFacts($bytes, $needle, $prefixSymbols), $term, $prefixSymbols);
        foreach ($symbols as $symbol => $location) {
            $symbolLocations[] = [$symbol, $location, $service];
            if ($location['location_kind'] === 'ast_fact') {
                $symbolOwners[strtolower(ctxClass($symbol))] = [$service, ctxModuleOf($location['file'])];
            }
        }
    }
    foreach ($symbolLocations as [$symbol, $location, $service]) {
        $class = strtolower(ctxClass($symbol));
        [$owner, $module] = $location['location_kind'] === 'ast_fact'
            ? [$service, ctxModuleOf($location['file'])]
            : ($symbolOwners[$class] ?? [null, null]);
        if ($owner === null) {
            foreach ($namespaces as $namespace => $candidate) {
                if (str_starts_with($class, $namespace)) {
                    [$owner, $module] = [$candidate['service'], $candidate['name']];
                    break;
                }
            }
        }
        $add('symbol', $symbol, [
            'owner_service' => $owner, 'owner_module' => $module, ...$location, 'facts_service' => $service,
            'next_command' => $module === null ? null : 'php tools/bin/ctx slice '.$module,
        ], [ctxShortSymbol($symbol)]);
    }
    usort($hits, static fn (array $a, array $b): int => [
        $a['match'] !== 'exact', $a['kind'] === 'symbol', $a['kind'], $a['id'], $a['owner_service'],
    ] <=> [
        $b['match'] !== 'exact', $b['kind'] === 'symbol', $b['kind'], $b['id'], $b['owner_service'],
    ]);

    $total = count($hits);
    $hits = array_slice($hits, 0, CTX_LOCATE_LIMIT);
    $checked = [];
    foreach ($hits as &$hit) {
        $service = $hit['owner_service'];
        $checked[] = $service;
        if (isset($hit['facts_service'])) {
            $checked[] = $hit['facts_service'];
            unset($hit['facts_service']);
        }
        $id = $hit['id'];
        if ($hit['kind'] === 'table') {
            $qualified = ($hit['schema'] ?? '').'.'.$id;
            $hit['models'] = [];
            foreach (isset($services[$service]) ? $load($service, 'table_accesses') : [] as $access) {
                if (($access['kind'] ?? null) === 'eloquent_model' && in_array($access['table'] ?? null, [$id, $qualified], true)) {
                    $hit['models'][] = ['symbol' => $access['symbol'] ?? null, 'file' => $access['file'] ?? null, 'line' => $access['line'] ?? null];
                }
            }
        } elseif ($hit['kind'] === 'wire_operation') {
            $wire = array_values(array_filter($load($service, 'wire_handlers'), static fn (array $row): bool => ($row['operation_id'] ?? null) === $id));
            $registration = $wire[0] ?? [];
            $hit['owner_module'] = ctxOperationModule($root, $id, $services[$service], $wire);
            $hit['handler'] = ctxWireSlots($registration)['handler'][0] ?? null;
            $hit['file'] = $registration['file'] ?? $hit['file'];
            $hit['line'] = $registration['line'] ?? null;
        }
    }
    unset($hit);
    foreach (contextStrings(array_filter($checked)) as $service) {
        if (isset($services[$service])) {
            $matched[$service] = ctxFactsFreshness($root, $service);
        }
    }
    $stale = array_keys(array_filter($matched, static fn (string $status): bool => $status !== 'fresh'));

    return ['schema_version' => 'edufy.ctx-locate.v1', 'query' => $query, ...($prefixSymbols ? ['total_hits' => $total] : []), 'freshness' => [
        'status' => $hits === [] && $missing === [] ? 'unverified' : (in_array('stale', $matched, true) ? 'stale' : ($matched !== [] && $missing === [] && $stale === [] ? 'fresh' : 'missing')),
        'stale_services' => contextStrings([...$stale, ...$missing]),
        'checked_services' => array_keys($matched),
    ], 'hits' => $hits];
}

/** Read selected top-level sections without decoding irrelevant edges in large canonical exports. */
function ctxDecodeSections(string $bytes, array $sections): array
{
    $coverage = strpos($bytes, ",\n    \"coverage\":");
    $document = $coverage === false ? null : json_decode(substr($bytes, 0, $coverage).'}', true);
    if (! is_array($document)) {
        return (array) json_decode($bytes, true);
    }
    foreach ($sections as $section) {
        $header = "\n    ".'"'.$section.'": ';
        $start = strpos($bytes, $header, $coverage);
        if ($start === false) {
            continue;
        }
        $start += strlen($header);
        $end = match ($bytes[$start] ?? '') {
            '[' => ']',
            '{' => '}',
            default => null,
        };
        if ($end === null) {
            return (array) json_decode($bytes, true);
        }
        if (($bytes[$start + 1] ?? '') === $end) {
            $document[$section] = [];
            continue;
        }
        $offset = strpos($bytes, "\n    ".$end, $start);
        $rows = $offset === false ? null : json_decode(substr($bytes, $start, $offset + 6 - $start), true);
        if (! is_array($rows)) {
            return (array) json_decode($bytes, true);
        }
        $document[$section] = $rows;
    }

    return $document;
}

function ctxFactsSection(string $root, string $service, string $section): array
{
    $path = $root.'/architecture/generated/ast-facts/'.$service.'.json';
    if (! is_file($path)) {
        return [];
    }
    $rows = ctxDecodeSections((string) file_get_contents($path), [$section])[$section] ?? [];

    return is_array($rows) ? $rows : [];
}

function ctxMayContainSymbol(string $bytes, string $needle, bool $prefix): bool
{
    $candidate = $prefix ? stripos($bytes, $needle) !== false
        : stripos($bytes, '\\'.$needle.'"') !== false || stripos($bytes, '\\'.$needle.'::') !== false
            || stripos($bytes, '"'.$needle.'"') !== false || stripos($bytes, '"'.$needle.'::') !== false;
    if (! $candidate) {
        return false;
    }
    $suffix = preg_quote($needle, '~').($prefix ? '' : '(?="|::)');
    $namespace = '(?:[A-Za-z_][A-Za-z0-9_]*'.preg_quote('\\\\', '~').')';

    return preg_match('~"(?:abstract|caller|class|from|provider_class|symbol|to)"\s*:\s*"'.$namespace.'*'.$suffix
        .'|"'.$namespace.'+'.$suffix.'~i', $bytes) === 1;
}

/** Locate only needs the edge rows that mention the query, even for a large service. */
function ctxSymbolFacts(string $bytes, string $needle, bool $prefix): array
{
    $header = "\n    \"call_edges\": [\n        {\n";
    $start = strpos($bytes, $header);
    if ($start === false) {
        return (array) json_decode($bytes, true);
    }
    $start += strlen($header);
    $end = strpos($bytes, "\n        }\n    ]", $start);
    if ($end === false) {
        return (array) json_decode($bytes, true);
    }
    $document = ctxDecodeSections($bytes, array_values(array_diff(AST_FACT_SECTIONS, ['call_edges'])));
    $document['call_edges'] = [];
    $symbol = '~(?:"|'.preg_quote('\\', '~').')'.preg_quote($needle, '~').($prefix ? '' : '(?="|::)').'~i';
    foreach (explode("\n        },\n        {\n", substr($bytes, $start, $end - $start)) as $row) {
        if (preg_match($symbol, $row) === 1) {
            $edge = json_decode('{'.$row.'}', true);
            if (! is_array($edge)) {
                return (array) json_decode($bytes, true);
            }
            $document['call_edges'][] = $edge;
        }
    }

    return $document;
}

function ctxMatchingSymbols(array $facts, string $term, bool $prefix): array
{
    $symbols = [];
    $add = static function (?string $symbol, array $row, bool $reference = false) use ($term, $prefix, &$symbols): void {
        if ($symbol === null || stripos($symbol, $term) === false || str_contains($symbol, '.') || ! is_string($row['file'] ?? null)) {
            return;
        }
        foreach (array_unique([$symbol, ctxClass($symbol)]) as $name) {
            $full = strtolower($name);
            $short = strtolower(ctxShortSymbol($name));
            if ($prefix ? ! str_starts_with($full, $term) && ! str_starts_with($short, $term) : $full !== $term && $short !== $term) {
                continue;
            }
            $location = ['file' => $row['file'], 'line' => $row['line'] ?? null, 'location_kind' => $reference ? 'reference' : 'ast_fact'];
            if (! isset($symbols[$name]) || ($symbols[$name]['location_kind'] === 'reference' && ! $reference)) {
                $symbols[$name] = $location;
            }
        }
    };
    foreach ($facts['table_accesses'] ?? [] as $row) {
        $add($row['symbol'] ?? null, $row);
    }
    foreach ($facts['call_edges'] ?? [] as $row) {
        $add($row['from'] ?? null, $row);
        $add($row['to'] ?? null, $row, true);
    }
    foreach ($facts['capability_uses'] ?? [] as $row) {
        $add($row['caller'] ?? null, $row);
    }
    foreach ($facts['container_bindings'] ?? [] as $row) {
        foreach ([$row['abstract'] ?? null, $row['provider_class'] ?? null, ...($row['concretes'] ?? [])] as $symbol) {
            $add($symbol, $row, true);
        }
    }
    foreach ($facts['wire_handlers'] ?? [] as $row) {
        foreach (ctxWireSlots($row) as $callbacks) {
            foreach ($callbacks as $symbol) {
                $add($symbol, $row, true);
            }
        }
    }

    return $symbols;
}

/** Walk static AST call edges and expand container-bound receivers, including unavailable branches. */
function ctxWalkFacts(array $facts, array $starts): array
{
    $outgoing = [];
    $bindings = [];
    foreach ($facts['call_edges'] ?? [] as $edge) {
        if ($edge['kind'] === 'fsm_definition') {
            continue; // fsm_fire targets the transition ID, which owns its callback edges.
        }
        $outgoing[$edge['from']][] = $edge;
    }
    foreach ($facts['container_bindings'] ?? [] as $binding) {
        if ($binding['abstract'] !== null) {
            $bindings[$binding['abstract']][] = $binding;
        }
    }

    $queue = $starts;
    $unresolved = false;
    $seen = $classes = $edges = $ports = $files = [];
    for ($index = 0; $index < count($queue); $index++) {
        $method = $queue[$index];
        if (isset($seen[$method])) {
            continue;
        }
        $seen[$method] = true;
        foreach ($outgoing[$method] ?? [] as $edge) {
            $edges[] = $edge;
            $files[$edge['file']] ??= $edge['line'];
            $queue[] = $edge['to'];
        }
        if (! str_contains($method, '::')) {
            continue;
        }
        [$class, $name] = explode('::', $method, 2);
        $classes[$class] ??= $method;
        foreach ($bindings[$class] ?? [] as $binding) {
            $ports[$class][] = $binding;
            $unresolved = $unresolved || $binding['binding_kind'] === 'unresolved';
            foreach ($binding['concretes'] as $concrete) {
                $queue[] = $concrete.'::'.$name;
            }
        }
    }
    $capabilities = [];
    foreach ($facts['capability_uses'] ?? [] as $use) {
        if (isset($seen[$use['caller']])) {
            if ($use['capability_id'] !== null) {
                $capabilities[] = $use;
            } else {
                $unresolved = true;
            }
            $files[$use['file']] ??= $use['line'];
        }
    }
    $tables = [];
    foreach ($facts['table_accesses'] ?? [] as $table) {
        // v1 exports a class for many SQL accesses. Include its accesses conservatively.
        $symbol = $table['symbol'] ?? '';
        $via = str_contains($symbol, '::') ? (isset($seen[$symbol]) ? $symbol : null) : ($classes[$symbol] ?? null);
        if ($via !== null) {
            $tables[] = $table + ['via' => $via];
            $files[$table['file']] ??= $table['line'];
        }
    }

    return ['methods' => count($seen), 'edges' => $edges, 'ports' => $ports,
        'capabilities' => $capabilities, 'tables' => $tables, 'files' => $files, 'unresolved' => $unresolved];
}

function ctxFactStarts(array $facts, string $target): array
{
    if (! str_contains($target, '::')) {
        $starts = [];
        foreach ($facts['wire_handlers'] ?? [] as $wire) {
            if ($wire['operation_id'] === $target) {
                foreach (ctxWireSlots($wire) as $callbacks) {
                    array_push($starts, ...$callbacks);
                }
            }
        }

        return array_values(array_unique($starts));
    }

    $target = strtolower(ltrim($target, '\\'));
    $matches = [];
    $add = static function (string $symbol) use ($target, &$matches): void {
        if (strtolower($symbol) === $target || strtolower(ctxShortSymbol($symbol)) === $target) {
            $matches[$symbol] = true;
        }
    };
    foreach ($facts['call_edges'] ?? [] as $edge) {
        $add($edge['from']);
        $add($edge['to']);
    }
    foreach ($facts['capability_uses'] ?? [] as $use) {
        $add($use['caller']);
    }
    foreach ($facts['table_accesses'] ?? [] as $table) {
        $add($table['symbol'] ?? '');
    }
    foreach ($facts['wire_handlers'] ?? [] as $wire) {
        foreach (ctxWireSlots($wire) as $callbacks) {
            foreach ($callbacks as $callback) {
                $add($callback);
            }
        }
    }

    $symbols = array_keys($matches);
    if (count($symbols) > 1) {
        sort($symbols);
        throw new \RuntimeException('Ambiguous method '.$target.'. Use FQCN: '.implode(', ', $symbols));
    }

    return $symbols;
}

function ctxOwnershipIndex(array $manifest): array
{
    $tables = [];
    foreach ($manifest['objects'] as $table) {
        if ($table['kind'] === 'table') {
            $tables[$table['name']][] = $table;
        }
    }

    return $tables;
}

/** Qualified SQL may name a foreign schema even if its table name is also owned locally. */
function ctxTableOwner(array $tables, string $name, string $service): array
{
    $parts = explode('.', $name, 2);
    $candidates = $tables[end($parts)] ?? [];
    if (count($parts) === 1 && count($candidates) === 1) {
        return $candidates[0];
    }
    foreach ($candidates as $table) {
        if (count($parts) === 2 ? ($table['schema'] ?? null) === $parts[0] : $table['owner_service'] === $service) {
            return $table;
        }
    }

    return [];
}

function ctxAcceptances(string $root): array
{
    $path = $root.'/tools/tests/release-acceptance.json';
    $scenarios = [];
    foreach ((is_file($path) ? readJson($path)['contours'] : []) as $contour) {
        foreach ($contour['scenarios'] as $scenario) {
            if (($scenario['disposition'] ?? null) !== 'mapped') {
                continue;
            }
            $scenario['contour'] = $contour['contour'];
            $scenarios[] = $scenario;
        }
    }

    return $scenarios;
}

/** Only accept subject-specific evidence. A mapped acceptance command alone is a test recommendation. */
function ctxEvidence(string $root, array $scenarios, array $subjects, string $bindingTier): string
{
    if ($bindingTier === 'bound_unavailable') {
        return $bindingTier;
    }
    $tier = $bindingTier;
    foreach ($scenarios as $scenario) {
        $mode = $scenario['binding_mode'] ?? null;
        $receipt = $scenario['receipt'] ?? null;
        if (is_string($receipt) && str_ends_with($receipt, '.json') && ! str_starts_with($receipt, '/')
            && ! in_array('..', explode('/', $receipt), true) && is_file($root.'/'.$receipt)) {
            $result = readJson($root.'/'.$receipt);
            if (($result['exit_code'] ?? $result['child_exit'] ?? null) === 0 && in_array($result['status'] ?? 'passed', ['passed', 'retained', 'done'], true)) {
                $mode = $result['binding_mode'] ?? null;
                $scenario = $result + $scenario;
                if ($mode === 'live' && ctxEvidenceMatches($subjects, $scenario)) {
                    return 'verified_in_live_env';
                }
            } else {
                continue;
            }
        }
        if (in_array($mode, ['double', 'mixed'], true) && ctxEvidenceMatches($subjects, $scenario)) {
            $tier = 'tested_with_double';
        }
    }

    return $tier;
}

function ctxEvidenceMatches(array $subjects, array $evidence): bool
{
    foreach ($subjects as $key => $id) {
        if ($id !== null && ($evidence[$key] ?? null) === $id) {
            return true;
        }
    }

    return false;
}

function ctxPort(array $binding, string $port, array $declaration = []): array
{
    $live = $unavailable = [];
    $unavailableOnly = false;
    foreach ($binding as $fact) {
        $unavailableOnly = $unavailableOnly || $fact['binding_kind'] === 'unavailable_only';
        foreach ($fact['live_concretes'] as $class) {
            if (in_array($fact['binding_kind'], ['live_only', 'conditional_live_or_unavailable'], true)
                && ! str_contains($class, '\\Unavailable\\') && ! in_array($class, $fact['unavailable_concretes'], true)) {
                $live[] = $class;
            }
        }
        array_push($unavailable, ...$fact['unavailable_concretes']);
        foreach ($fact['concretes'] as $class) {
            if (str_contains($class, '\\Unavailable\\')) {
                $unavailable[] = $class;
            }
        }
    }
    $live = contextStrings($live);
    $unavailable = contextStrings($unavailable);
    $kind = $live === [] ? ($unavailable === [] && ! $unavailableOnly ? 'unresolved' : 'unavailable_only')
        : ($unavailable === [] ? 'live_only' : 'conditional_live_or_unavailable');
    $row = ['port' => $port, ...$declaration, 'binding_kind' => $kind, 'live_concretes' => $live, 'unavailable_concretes' => $unavailable];
    if (isset($binding[0])) {
        $row['location'] = $binding[0]['file'].':'.$binding[0]['line'];
    }
    if ($live !== [] && $unavailable !== []) {
        $row['unavailable_evidence_tier'] = 'bound_unavailable';
    }
    $row['evidence_tier'] = $live !== [] ? 'bound_live' : ($kind === 'unavailable_only' ? 'bound_unavailable' : 'declared_in_catalog');

    return $row;
}

function ctxWireView(array $wire, array $facts, string $tier): array
{
    $slots = ctxWireSlots($wire);
    $entry = ['file' => $wire['file'], 'line' => $wire['line'], 'evidence_tier' => $tier];
    foreach ($slots as $slot => $callbacks) {
        if ($callbacks !== []) {
            $entry[$slot] = count($callbacks) === 1 ? $callbacks[0] : $callbacks;
        }
    }
    $boundaries = [];
    foreach ($wire['slots'] as $callbacks) {
        foreach ($callbacks as $callback) {
            foreach ($callback['wrapped_in'] as $wrapper) {
                $line = $wire['line'];
                foreach ($facts['call_edges'] ?? [] as $edge) {
                    if ($edge['file'] === $wire['file'] && ($edge['commit_boundary'] ?? false)
                        && $edge['line'] >= $wire['line'] && $edge['line'] <= $wire['line'] + 1
                        && str_ends_with($edge['to'], '::'.explode('::', $wrapper, 2)[1])) {
                        $line = $edge['line'];
                        break;
                    }
                }
                $boundaries[] = ['location' => $wire['file'].':'.$line, 'wrapper' => $wrapper,
                    'wraps' => $callback['class'].'::'.$callback['method'], 'evidence_tier' => $tier];
            }
        }
    }

    return [$entry, $boundaries];
}

function ctxSlice(string $root, string $target): array
{
    $operations = contextOperations($root);
    $services = ctxServices($root);
    $modules = array_column(readJson($root.'/architecture/manifests/modules.json')['modules'], null, 'name');
    $scenarios = ctxAcceptances($root);
    $evidence = array_filter($scenarios, static fn (array $scenario): bool => isset($scenario['binding_mode']) || isset($scenario['receipt']));
    $record = $operations[$target] ?? null;
    $scenario = null;
    if ($record !== null) {
        $kind = 'wire_operation';
        $service = $record['owner'];
        $module = null;
    } elseif (isset($modules[$target])) {
        $kind = 'module';
        $module = $target;
        $service = $modules[$module]['service'];
    } else {
        $kind = 'scenario';
        [$service, $module] = array_pad(explode(':', $target, 2), 2, null);
        if ($module === null || ($modules[$module]['service'] ?? null) !== $service) {
            foreach ($scenarios as $candidate) {
                if (in_array($target, [$candidate['id'] ?? null, $candidate['scenario'], $candidate['selector'],
                    $candidate['contour'], 'contour:'.$candidate['contour']], true)) {
                    $scenario = $candidate;
                    $module = ctxModuleOf($scenario['path']);
                    $service = $modules[$module]['service'] ?? null;
                    break;
                }
            }
        }
        if ($scenario === null && ($module === null || ($modules[$module]['service'] ?? null) !== $service)) {
            throw new \RuntimeException('unknown slice target '.$target);
        }
        if ($service === null) {
            $module = null;
        }
    }
    $sections = $record === null ? array_values(array_diff(AST_FACT_SECTIONS, ['call_edges'])) : AST_FACT_SECTIONS;
    $loaded = $service === null
        ? ['facts' => [], 'status' => 'not_applicable', 'freshness' => 'not_applicable', 'gaps' => []]
        : ctxReadFacts($root, $service, sections: $sections);
    $facts = $loaded['facts'];
    $wire = array_values(array_filter($facts['wire_handlers'] ?? [], static fn (array $row): bool =>
        $record !== null ? $row['operation_id'] === $target : ctxModuleOf($row['file']) === $module));
    if ($record !== null) {
        $module = ctxOperationModule($root, $target, $services[$service], $wire);
    }
    $card = $module === null ? [] : readJson($root.'/architecture/generated/modules/'.$module.'.json');
    $node = readJson($root.'/architecture/generated/dependencies.json')['modules'][$module] ?? [];
    $ownership = ctxOwnershipIndex(readJson($root.'/architecture/manifests/data-ownership.json'));
    $catalog = readJson($root.'/architecture/manifests/capabilities.json')['capabilities'];
    $contract = null;
    if ($record !== null) {
        $operation = $record['operation'];
        $schema = static function (string $reference) use ($record): string {
            $parts = [];
            foreach (explode('/', dirname($record['catalog']).'/'.$reference) as $part) {
                if ($part === '..') {
                    array_pop($parts);
                } elseif ($part !== '.') {
                    $parts[] = $part;
                }
            }

            return implode('/', $parts);
        };
        $contract = ['id' => $target, 'kind' => $operation['kind'], 'catalog' => $record['catalog'],
            'request_schema' => $schema($operation['request']), 'response_schemas' => (object) array_map($schema, $operation['responses'])];
    }
    $files = [];
    $boundaries = [];
    $entries = [];
    $starts = [];
    foreach ($wire as $registration) {
        $id = $registration['operation_id'];
        $tier = ctxEvidence($root, $evidence, ['operation_id' => $id],
            $registration['resolution'] === 'resolved' && ! empty($registration['slots']['handler']) && $id !== null ? 'bound_live' : 'declared_in_catalog');
        [$entry, $tx] = ctxWireView($registration, $facts, $tier);
        $entries[] = ['operation_id' => $id, ...$entry];
        array_push($boundaries, ...$tx);
        $files[$entry['file']] ??= $entry['line'];
        foreach (ctxWireSlots($registration) as $callbacks) {
            array_push($starts, ...$callbacks);
        }
    }
    $entrypoints = $record !== null ? ['wire_binding' => $entries[0] ?? [
        'evidence_tier' => ctxEvidence($root, $evidence, ['operation_id' => $target], 'declared_in_catalog'),
    ]] : ['provider' => $card['provider'] ?? null, 'wire_bindings' => $entries];
    if ($record !== null && count($entries) > 1) {
        $entrypoints['additional_wire_bindings'] = array_slice($entries, 1);
    }
    $walk = $record === null ? [] : ctxWalkFacts($facts, $starts);
    $belongs = static fn (array $row): bool => ctxModuleOf($row['file']) === $module;
    $bindings = $walk['ports'] ?? [];
    if ($record === null) {
        foreach ($facts['container_bindings'] ?? [] as $binding) {
            if ($binding['abstract'] !== null && $belongs($binding)) {
                $bindings[$binding['abstract']][] = $binding;
            }
        }
    }
    $ports = [];
    foreach ($bindings as $port => $binding) {
        $ports[$service.':'.$port] = ctxPort($loaded['freshness'] === 'fresh' ? $binding : [], $port);
    }

    $declarations = [];
    $consumerCommands = [];
    foreach ($record !== null ? [$target] : contextStrings([...($card['handlers'] ?? []), ...array_column($node['remote'] ?? [], 'operation')]) as $id) {
        foreach ($operations[$id]['operation']['ports'] ?? [] as $port) {
            if ($record === null && $port['consumer_module'] !== $module && ! in_array($id, $card['handlers'] ?? [], true)) {
                continue;
            }
            $key = $port['consumer_service'].':'.$port['port'];
            $declarations[$key][] = ['operation_id' => $id, ...$port];
            if ($port['consumer_module'] !== $module) {
                $consumerCommands[] = 'tools/bin/suite '.$port['consumer_service'].' '.$port['consumer_module'].' application';
            }
        }
    }
    $consumerFacts = [$service => $loaded];
    $freshness = $loaded['freshness'];
    foreach ($declarations as $key => $declared) {
        $port = $declared[0];
        $consumer = $port['consumer_service'];
        $consumerFacts[$consumer] ??= ctxReadFacts($root, $consumer, sections: ['container_bindings']);
        $snapshot = $consumerFacts[$consumer];
        if ($snapshot['freshness'] !== 'fresh' && $freshness !== 'stale') {
            $freshness = $snapshot['freshness'];
        }
        $consumerFact = $snapshot['freshness'] === 'fresh' ? $snapshot['facts'] : [];
        $binding = array_values(array_filter($consumerFact['container_bindings'] ?? [], static fn (array $row): bool => $row['abstract'] === $port['port']));
        $ports[$key] = ctxPort($binding, $port['port'], [
            'consumer' => $consumer.':'.$port['consumer_module'],
            'operations' => contextStrings(array_column($declared, 'operation_id')),
            'methods' => contextStrings(array_column($declared, 'method')),
        ]);
    }
    foreach ($ports as &$port) {
        $port['evidence_tier'] = ctxEvidence($root, $evidence, ['port' => $port['port']], $port['evidence_tier']);
    }
    unset($port);
    $uses = $record !== null ? $walk['capabilities'] : array_filter($facts['capability_uses'] ?? [], $belongs);
    $capabilities = [];
    foreach ($uses as $use) {
        $id = $use['capability_id'];
        if ($id === null) {
            continue;
        }
        $tier = $use['kind'] === 'unavailable_throw' ? 'bound_unavailable' : 'bound_live';
        $capabilities[$id.':'.$use['kind']] ??= [
            'id' => $id, 'available' => $catalog[$id]['available'] ?? null, 'owner' => $catalog[$id]['owner'] ?? null,
            'via' => $use['caller'], 'evidence_tier' => ctxEvidence($root, $evidence, ['capability_id' => $id], $tier),
        ];
        $files[$use['file']] ??= $use['line'];
    }
    $represented = array_fill_keys(array_column($capabilities, 'id'), true);
    foreach ($catalog as $id => $capability) {
        if (isset($represented[$id]) || $capability['owner'] !== $service) {
            continue;
        }
        $declaredHere = $record !== null ? $id === $target
            : (($capability['module'] ?? null) === $module || ($services[$service]['modules'] ?? []) === [$module]);
        if ($declaredHere) {
            $capabilities[] = ['id' => $id, 'available' => $capability['available'], 'owner' => $service,
                'via' => null, 'evidence_tier' => ctxEvidence($root, $evidence, ['capability_id' => $id], 'declared_in_catalog')];
        }
    }
    $tables = [];
    foreach ($record !== null ? $walk['tables'] : array_filter($facts['table_accesses'] ?? [], $belongs) as $access) {
        if ($access['table'] === null) {
            continue;
        }
        $table = ctxTableOwner($ownership, $access['table'], $service);
        $tables[$access['table'].':'.($access['symbol'] ?? '')] ??= [
            'table' => $access['table'], 'owner_service' => $table['owner_service'] ?? null,
            'owner_module' => $table['owner_module'] ?? null, 'source' => $access['kind'],
            'symbol' => $access['symbol'] ?? null,
        ];
    }
    if ($record !== null) {
        foreach ($walk['edges'] as $edge) {
            if ($edge['commit_boundary'] ?? false) {
                $boundaries[] = ['location' => $edge['file'].':'.$edge['line'], 'wrapper' => $edge['to'],
                    'wraps' => $edge['from'], 'evidence_tier' => 'bound_live'];
            }
        }
        $files += $walk['files'];
    }
    if (isset($card['provider']['path']) && ! isset($files[$card['provider']['path']])) {
        $files[$card['provider']['path']] = null;
    }
    if ($scenario !== null) {
        $files[$scenario['path']] = null;
    }
    $locations = [];
    foreach ($files as $file => $line) {
        $locations[] = $line === null ? $file : $file.':'.max(1, $line - 2).'-'.($line + 3);
    }
    if (isset($card['passport'])) {
        $locations[] = $card['passport'];
    }
    $scoped = $module === null ? null : 'tools/bin/suite '.$service.' '.$module.' application';
    if ($scenario !== null && $module === null) {
        $scoped = $scenario['command'];
    } elseif ($scenario !== null) {
        $suite = str_contains($scenario['path'], '/tests/Unit/') ? 'unit'
            : (str_contains($scenario['path'], '/tests/Integration/') ? 'integration' : 'application');
        $scoped = 'tools/bin/suite '.$service.' '.$module.' '.$suite.' --filter='.escapeshellarg($scenario['selector']);
    }
    $gaps = array_values(array_filter($loaded['gaps'], static fn (mixed $gap): bool => ! isset($gap['file'])
        || ($record !== null ? isset($files[$gap['file']]) : $belongs($gap))));
    if ($record !== null && $wire === []) {
        $gaps[] = ['reason' => 'No AST wire handler binding', 'operation_id' => $target];
    }
    $slice = [
        'schema_version' => 'edufy.ctx-slice.v1', 'target' => $target, 'target_kind' => $kind,
        'service' => $service, 'module' => $module,
        ...($contract === null ? [] : ['contract' => $contract]),
        'entrypoints' => $entrypoints, 'commit_boundaries' => $boundaries,
        'ports' => array_values($ports),
        'tables' => ['explicit' => array_values($tables), 'manifest_slice' => $card['owns_tables'] ?? []],
        'capabilities' => array_values($capabilities),
        'coverage' => ['status' => $loaded['status'] === 'complete' && $gaps !== [] ? 'partial' : $loaded['status'],
            'freshness' => $freshness, 'gaps' => $gaps],
        'tests' => ['scoped_command' => $scoped, 'consumer_commands' => contextStrings($consumerCommands)],
        'files_to_read_l3' => $locations,
    ];

    return ctxBudgetSlice($slice);
}

/** Keep the nearest facts from each section. Omission counts make the size limit visible. */
function ctxBudgetSlice(array $slice): array
{
    $lists = [
        'files_to_read_l3' => &$slice['files_to_read_l3'],
        'explicit_tables' => &$slice['tables']['explicit'],
        'capabilities' => &$slice['capabilities'],
        'ports' => &$slice['ports'],
        'commit_boundaries' => &$slice['commit_boundaries'],
        'gaps' => &$slice['coverage']['gaps'],
        'consumer_commands' => &$slice['tests']['consumer_commands'],
    ];
    foreach (['wire_bindings', 'additional_wire_bindings'] as $field) {
        if (isset($slice['entrypoints'][$field])) {
            $lists[$field] = &$slice['entrypoints'][$field];
        }
    }
    $listed = array_map('count', $lists);
    $size = strlen(ctxJson($slice));
    while ($size > CTX_SLICE_BYTES) {
        arsort($listed);
        $field = array_key_first($listed);
        if ($listed[$field] <= 1) {
            if (! isset($lists['manifest_slice'])) {
                $lists['manifest_slice'] = &$slice['tables']['manifest_slice'];
                $listed['manifest_slice'] = count($lists['manifest_slice']);
                continue;
            }
            if ($listed[$field] === 0) {
                break;
            }
        }
        $remaining = max(0, $listed[$field] - max(1, intdiv($listed[$field], 8)));
        $slice['omitted'][$field] = ($slice['omitted'][$field] ?? 0) + $listed[$field] - $remaining;
        $lists[$field] = array_slice($lists[$field], 0, $remaining);
        $listed[$field] = $remaining;
        $size = strlen(ctxJson($slice));
    }

    return $slice;
}

function formatCtxLocateText(array $doc): string
{
    $count = count($doc['hits']);
    $found = $doc['total_hits'] ?? $count;
    $text = 'LOCATE '.$doc['query'].' ('.$found.($found === 1 ? ' hit' : ' hits').', AST '.$doc['freshness']['status'].")\n";
    foreach ($doc['hits'] as $hit) {
        $chunk = '  '.$hit['kind'].' '.$hit['id'].' ['.$hit['match']."]\n";
        $chunk .= '  owner service='.($hit['owner_service'] ?? '?').' module='.($hit['owner_module'] ?? '?');
        $chunk .= isset($hit['schema']) ? ' schema='.$hit['schema']."\n" : "\n";
        foreach ($hit['models'] ?? [] as $model) {
            $chunk .= '  model '.$model['symbol'].' ('.$model['file'].':'.$model['line'].")\n";
        }
        foreach (['handler', 'migration', 'file', 'next_command'] as $field) {
            if (isset($hit[$field])) {
                $chunk .= '  '.($field === 'next_command' ? 'next' : $field).' '.$hit[$field]
                    .($field === 'file' && isset($hit['line']) ? ':'.$hit['line'] : '')."\n";
            }
        }
        if (strlen($text.$chunk) > 2400) {
            $text .= "  See --json for up to ".CTX_LOCATE_LIMIT." hits.\n";
            break;
        }
        $text .= $chunk;
    }

    return $text;
}

function formatCtxSliceText(array $doc): string
{
    return renderCompactSummaryMarkdown($doc);
}

function renderCompactSummaryMarkdown(array $slice): string
{
    $text = '# '.$slice['target']."\n";
    if ($slice['service'] !== null) {
        $text .= "\n".'Owner '.implode(':', array_filter([$slice['service'], $slice['module']])).' · AST '
            .$slice['coverage']['freshness'].' / '.$slice['coverage']['status']."\n";
    }
    $entries = [];
    if (isset($slice['entrypoints']['provider']['path'])) {
        $entries[] = $slice['entrypoints']['provider']['path'];
    }
    foreach ([$slice['entrypoints']['wire_binding'] ?? [], ...($slice['entrypoints']['wire_bindings'] ?? [])] as $entry) {
        if (isset($entry['file'])) {
            $entries[] = ($entry['operation_id'] ?? $slice['target']).' · '.$entry['file'].':'.$entry['line'].' · '.$entry['evidence_tier'];
        }
    }
    $sections = [
        'Tests' => array_filter([$slice['tests']['scoped_command'], ...$slice['tests']['consumer_commands']]),
        'Entrypoints' => $entries,
        'Files to read' => $slice['files_to_read_l3'],
        'Ports' => array_map(static fn (array $row): string => $row['port'].' · '.$row['evidence_tier'], $slice['ports']),
        'Owned tables' => $slice['tables']['manifest_slice'],
    ];
    foreach ($sections as $title => $lines) {
        if ($lines === []) {
            continue;
        }
        $text .= "\n## ".$title."\n\n";
        $count = 0;
        foreach ($lines as $line) {
            if ($count >= 10 || strlen($text.$line) > 3600) {
                $text .= "- More detail in the JSON slice.\n";
                break;
            }
            $text .= '- `'.$line."`\n";
            $count++;
        }
    }

    return $text;
}
