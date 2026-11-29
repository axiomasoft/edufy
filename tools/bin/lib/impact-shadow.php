<?php

declare(strict_types=1);

namespace EdufyTools;

/** Advisory only: canonical manifests, never the potentially stale generated dependency graph. */
function impactShadowGit(string $root, array $arguments): string
{
    $process = proc_open(['git', '-C', $root, ...$arguments], [0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new \RuntimeException('cannot start Git input reader');
    }
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $result === false) {
        throw new \RuntimeException('cannot read Git inputs');
    }

    return $result;
}

function impactShadowCommit(string $root, string $reference): string
{
    return trim(impactShadowGit($root, ['rev-parse', '--verify', '--end-of-options', $reference.'^{commit}']));
}

/** @return array{documents: array<string, array>, fingerprint: string} */
function impactShadowSnapshot(string $root, ?string $commit): array
{
    $pattern = '#^(?:apps/[a-z][a-z0-9]*/(?:service\.json|tests/owner-boundaries\.json)|modules/[a-z][a-z0-9]*/[A-Z][A-Za-z0-9]*/(?:composer\.json|tests/owner-boundaries\.json)|contracts/[a-z][a-z0-9]*/http/v1/operations\.json)$#D';
    if ($commit !== null) {
        $paths = explode("\n", impactShadowGit($root, ['ls-tree', '-r', '--name-only', $commit]));
    } else {
        $paths = [];
        foreach (['apps/*/service.json', 'apps/*/tests/owner-boundaries.json', 'modules/*/*/composer.json',
            'modules/*/*/tests/owner-boundaries.json', 'contracts/*/http/v1/operations.json'] as $glob) {
            foreach (glob($root.'/'.$glob) ?: [] as $file) {
                $paths[] = substr($file, strlen($root) + 1);
            }
        }
    }
    $documents = $hashes = [];
    foreach ($paths as $path) {
        if (preg_match($pattern, $path) !== 1) {
            continue;
        }
        if (! ledgerRegularFile($root, $commit, $path)) {
            throw new \RuntimeException('nonregular topology input: '.$path);
        }
        $bytes = $commit === null ? @file_get_contents($root.'/'.$path) : impactShadowGit($root, ['show', $commit.':'.$path]);
        try {
            $document = $bytes === false ? null : json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('malformed topology input: '.$path);
        }
        if (! is_array($document)) {
            throw new \RuntimeException('invalid topology input: '.$path);
        }
        $documents[$path] = $document;
        $hashes[$path] = hash('sha256', $bytes);
    }
    ksort($documents);
    ksort($hashes);

    return ['documents' => $documents, 'fingerprint' => hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR))];
}

/** @return list<string> */
function impactShadowStrings(mixed $values, string $source): array
{
    if (! is_array($values) || ! array_is_list($values)
        || array_filter($values, static fn (mixed $value): bool => ! is_string($value)) !== []) {
        throw new \RuntimeException('invalid declaration: '.$source);
    }

    return $values;
}

/** Optional object-shaped declaration; a malformed parent must never erase its nested edges. */
function impactShadowObject(array $document, string $key, string $source): array
{
    if (! array_key_exists($key, $document)) {
        return [];
    }
    $value = $document[$key];
    if (! is_array($value) || $value !== [] && array_is_list($value)) {
        throw new \RuntimeException('invalid declaration: '.$source.'#'.$key);
    }

    return $value;
}

/** Collect owners before interpreting edges, preserving ownership on invalid/moved edge fallback. */
function impactShadowOwners(array $documents): array
{
    $services = $modules = [];
    foreach ($documents as $path => $document) {
        if (preg_match('#^apps/([^/]+)/service\.json$#D', $path, $match)) {
            $id = $match[1];
            if (($document['id'] ?? null) !== $id) {
                throw new \RuntimeException('invalid service identity: '.$path);
            }
            $services[$id] = $document;
            foreach (impactShadowStrings($document['modules'] ?? null, $path) as $module) {
                if (preg_match(MODULE_NAME, $module) !== 1) {
                    throw new \RuntimeException('invalid module identity: '.$path);
                }
                $modules[$id.':'.$module] = $id;
            }
        }
    }
    if ($services === []) {
        throw new \RuntimeException('no services in topology');
    }

    return [$services, $modules];
}

/** Dependency -> consumer edges, with service owner nodes kept distinct from whole-service selection. */
function impactShadowTopology(array $documents): array
{
    [$services, $modules] = impactShadowOwners($documents);
    $packages = $namedModules = $edges = [];
    $add = static function (string $from, string $to, string $kind, string $source) use (&$edges): void {
        if ($from !== $to) {
            $edge = compact('from', 'to', 'kind', 'source');
            $edges[json_encode($edge, JSON_THROW_ON_ERROR)] = $edge;
        }
    };
    foreach ($modules as $key => $id) {
        [, $module] = explode(':', $key);
        $path = 'modules/'.$id.'/'.$module.'/composer.json';
        $composer = $documents[$path] ?? null;
        if (! is_array($composer) || ! is_string($composer['name'] ?? null)
            || isset($packages[$composer['name']]) || isset($namedModules[$module])) {
            throw new \RuntimeException('missing or ambiguous module manifest: '.$path);
        }
        $packages[$composer['name']] = $key;
        $namedModules[$module] = $key;
    }
    $events = [];
    foreach ($services as $id => $document) {
        $source = 'apps/'.$id.'/service.json';
        foreach (['provides', 'consumes'] as $kind) {
            if (! array_key_exists($kind, $document)) {
                throw new \RuntimeException('invalid declaration: '.$source.'#'.$kind.' is missing');
            }
            $declaration = impactShadowObject($document, $kind, $source);
            foreach (['http', 'events'] as $channel) {
                impactShadowStrings($declaration[$channel] ?? null, $source);
            }
        }
        foreach (impactShadowStrings($document['provides']['events'] ?? [], $source) as $event) {
            if (isset($events[$event]) && $events[$event] !== $id) {
                throw new \RuntimeException('ambiguous event owner: '.$source);
            }
            $events[$event] = $id;
        }
    }
    foreach ($services as $id => $document) {
        $source = 'apps/'.$id.'/service.json';
        foreach (impactShadowStrings($document['consumes']['http'] ?? [], $source) as $operation) {
            $owner = explode('.', $operation, 2)[0];
            if (! isset($services[$owner])) {
                throw new \RuntimeException('unknown HTTP owner: '.$source);
            }
            if ($owner !== $id) {
                $add('owner:'.$owner, 'service:'.$id, 'http', $source);
            }
        }
        foreach (impactShadowStrings($document['consumes']['events'] ?? [], $source) as $event) {
            $owner = $events[$event] ?? null;
            if ($owner === null) {
                throw new \RuntimeException('unknown event owner: '.$source);
            }
            if ($owner !== $id) {
                $add('owner:'.$owner, 'service:'.$id, 'event', $source);
            }
        }
    }
    foreach ($documents as $path => $document) {
        if (preg_match('#^modules/([^/]+)/([^/]+)/composer\.json$#D', $path, $match)) {
            $key = $match[1].':'.$match[2];
            if (! isset($modules[$key])) {
                throw new \RuntimeException('unregistered module: '.$path);
            }
            foreach (['require', 'require-dev'] as $require) {
                if (array_key_exists($require, $document) && (! is_array($document[$require])
                    || $document[$require] !== [] && array_is_list($document[$require]))) {
                    throw new \RuntimeException('invalid package requirements: '.$path);
                }
                foreach (array_keys($document[$require] ?? []) as $package) {
                    $dependency = $packages[$package] ?? null;
                    if ($dependency !== null) {
                        $add('module:'.$dependency, 'module:'.$key, 'module-'.$require, $path);
                    }
                }
            }
            if (! array_key_exists('extra', $document)) {
                throw new \RuntimeException('invalid declaration: '.$path.'#extra is missing');
            }
            $extra = impactShadowObject($document, 'extra', $path);
            if (! array_key_exists('edufy', $extra)) {
                throw new \RuntimeException('invalid declaration: '.$path.'#extra.edufy is missing');
            }
            $edufy = impactShadowObject($extra, 'edufy', $path);
            foreach (impactShadowStrings($edufy['depends_on'] ?? null, $path) as $name) {
                if (! isset($namedModules[$name])) {
                    throw new \RuntimeException('unknown declared module: '.$path);
                }
                $add('module:'.$namedModules[$name], 'module:'.$key, 'declared-module', $path);
            }
        } elseif (preg_match('#^(apps/([^/]+)|modules/([^/]+)/([^/]+))/tests/owner-boundaries\.json$#D', $path, $match)) {
            $id = $match[2] !== '' ? $match[2] : $match[3];
            $to = $match[2] !== '' ? 'service:'.$id : 'module:'.$id.':'.$match[4];
            if (! isset($services[$id]) || str_starts_with($to, 'module:') && ! isset($modules[substr($to, 7)])) {
                throw new \RuntimeException('unknown fixture consumer: '.$path);
            }
            $cases = array_key_exists('tests', $document) ? $document['tests'] : [];
            if (! is_array($cases) || ! array_is_list($cases)) {
                throw new \RuntimeException('invalid fixture cases: '.$path);
            }
            foreach ([$document, ...$cases] as $case) {
                if (! is_array($case)) {
                    throw new \RuntimeException('invalid fixture case: '.$path);
                }
                if (array_key_exists('class', $case) && ! is_string($case['class'])) {
                    throw new \RuntimeException('invalid fixture class: '.$path);
                }
                foreach (['owners', 'runtime_apps'] as $kind) {
                    foreach (impactShadowStrings(array_key_exists($kind, $case) ? $case[$kind] : [], $path) as $owner) {
                        if (! isset($services[$owner])) {
                            throw new \RuntimeException('unknown fixture owner: '.$path);
                        }
                        // The owner service may provide fixtures to another module of that same service.
                        $add('owner:'.$owner, $to, 'fixture-'.$kind, $path.(isset($case['class']) ? '#'.$case['class'] : ''));
                    }
                }
            }
        } elseif (preg_match('#^contracts/([^/]+)/http/v1/operations\.json$#D', $path, $match)) {
            $owner = $match[1];
            if (($document['owner'] ?? null) !== $owner || ! isset($services[$owner])
                || ! is_array($document['operations'] ?? null) || ! array_is_list($document['operations'])) {
                throw new \RuntimeException('invalid contract owner: '.$path);
            }
            foreach ($document['operations'] as $operation) {
                if (! is_array($operation) || ! is_string($operation['id'] ?? null)
                    || array_key_exists('ports', $operation) && (! is_array($operation['ports']) || ! array_is_list($operation['ports']))) {
                    throw new \RuntimeException('invalid contract ports: '.$path);
                }
                foreach ($operation['ports'] ?? [] as $port) {
                    if (! is_array($port) || ! is_string($port['consumer_service'] ?? null) || ! is_string($port['consumer_module'] ?? null)) {
                        throw new \RuntimeException('invalid contract consumer: '.$path);
                    }
                    $key = ($port['consumer_service'] ?? '').':'.($port['consumer_module'] ?? '');
                    if (! isset($modules[$key])) {
                        throw new \RuntimeException('unknown contract consumer: '.$path);
                    }
                    $add('owner:'.$owner, 'module:'.$key, 'contract-port', $path.'#'.($operation['id'] ?? ''));
                }
            }
        }
    }

    return compact('services', 'modules', 'edges');
}

function impactShadow(string $root, array $args, array $opts, array $legacyPaths, array $legacyServices, ?array $ledgerComparison): array
{
    $scope = $opts['scope'] ?? (isset($opts['files']) ? 'task' : 'pr');
    $paths = $legacyPaths;
    $serviceMap = $legacyServices;
    $moduleMap = [];
    foreach ($serviceMap as $id => $service) {
        foreach ($service['modules'] ?? [] as $module) {
            $moduleMap[$id.':'.$module] = $id;
        }
    }
    $reasons = $usedEdges = $limitations = [];
    $base = $head = $baseSnapshot = $candidateSnapshot = null;
    $full = isset($opts['full']);
    $failure = $full ? 'qualification/full scope' : null;
    $queue = [];
    try {
        if (! $full) {
            $base = impactShadowCommit($root, (string) ($args[0] ?? $opts['ledger-base'] ?? 'HEAD'));
            $head = $scope === 'task' ? null : impactShadowCommit($root, (string) ($args[1] ?? 'HEAD'));
            if ($scope === 'task') {
                if (isset($args[1]) && impactShadowCommit($root, $args[1]) !== impactShadowCommit($root, 'HEAD')) {
                    throw new \RuntimeException('task scope requires HEAD and its worktree');
                }
                $tracked = impactShadowGit($root, ['-c', 'core.quotepath=off', 'diff', '--name-only', '--no-renames', $base, '--']);
                $untracked = impactShadowGit($root, ['-c', 'core.quotepath=off', 'ls-files', '--others', '--exclude-standard']);
                $paths = array_values(array_unique([...$paths, ...array_filter(explode("\n", $tracked)), ...array_filter(explode("\n", $untracked))]));
            }
            $baseSnapshot = impactShadowSnapshot($root, $base);
            [$serviceMap, $moduleMap] = impactShadowOwners($baseSnapshot['documents']);
            $candidateSnapshot = impactShadowSnapshot($root, $head);
            [$candidateServices, $candidateModules] = impactShadowOwners($candidateSnapshot['documents']);
            $serviceMap += $candidateServices;
            $moduleMap += $candidateModules;
            $before = impactShadowTopology($baseSnapshot['documents']);
            $after = impactShadowTopology($candidateSnapshot['documents']);
            $serviceMap = $before['services'] + $after['services'];
            $moduleMap = $before['modules'] + $after['modules'];
            $edges = $before['edges'] + $after['edges'];
            foreach ($edges as $key => &$edge) {
                $edge['snapshots'] = array_values(array_filter([isset($before['edges'][$key]) ? 'baseline' : null, isset($after['edges'][$key]) ? 'candidate' : null]));
            }
            unset($edge);
            if (array_keys($before['modules']) !== array_keys($after['modules']) || array_keys($before['services']) !== array_keys($after['services'])) {
                throw new \RuntimeException('module/service ownership changed; broad qualification required');
            }
            $nativeOwners = $ledgerComparison !== null && in_array('architecture/ledger/test-migration.json', $paths, true)
                ? additiveLedgerOwners($root, $ledgerComparison, $paths, $after['services']) : null;
            foreach ($paths as $path) {
                $segments = explode('/', $path);
                if ($path === 'architecture/ledger/test-migration.json' && $nativeOwners !== null) {
                    foreach ($nativeOwners as [$id, $module]) {
                        $queue[] = ['module:'.$id.':'.$module, 'native-ledger:'.$path];
                    }
                } elseif (in_array($path, GLOBAL_ROOT_FILES, true) || array_filter(GLOBAL_PREFIXES, static fn (string $prefix): bool => str_starts_with($path, $prefix)) !== []) {
                    throw new \RuntimeException('global path: '.$path);
                } elseif ($path === 'scripts/build-private-documentation.mjs'
                    || array_filter(DOC_PREFIXES, static fn (string $prefix): bool => str_starts_with($path, $prefix)) !== []
                    || count($segments) === 1 && str_ends_with($path, '.md')
                    || $segments[0] === 'contracts' && count($segments) === 2 && str_ends_with($path, '.md')) {
                    continue;
                } elseif ($segments[0] === 'modules' && count($segments) >= 4 && isset($moduleMap[$segments[1].':'.$segments[2]])) {
                    $queue[] = ['module:'.$segments[1].':'.$segments[2], 'changed:'.$path];
                } elseif ($segments[0] === 'apps' && count($segments) >= 3 && isset($serviceMap[$segments[1]])) {
                    $queue[] = ['service:'.$segments[1], 'changed:'.$path];
                } elseif ($segments[0] === 'contracts' && count($segments) >= 3 && isset($serviceMap[$segments[1]])) {
                    $queue[] = ['service:'.$segments[1], 'contract-owner:'.$path];
                } else {
                    throw new \RuntimeException('unknown path: '.$path);
                }
            }
            $adjacent = [];
            foreach ($edges as $edge) {
                $adjacent[$edge['from']][] = $edge;
            }
            $visited = [];
            for ($index = 0; $index < count($queue); $index++) {
                [$node, $reason] = $queue[$index];
                $reasons[$node][] = $reason;
                if (isset($visited[$node])) {
                    continue;
                }
                $visited[$node] = true;
                if (str_starts_with($node, 'module:')) {
                    $key = substr($node, 7);
                    $queue[] = ['owner:'.$moduleMap[$key], 'implementation-owner:'.$key];
                } elseif (str_starts_with($node, 'service:')) {
                    $id = substr($node, 8);
                    $queue[] = ['owner:'.$id, 'service-owner:'.$id];
                    foreach ($moduleMap as $key => $owner) {
                        if ($owner === $id) {
                            $queue[] = ['module:'.$key, 'whole-service:'.$id];
                        }
                    }
                }
                foreach ($adjacent[$node] ?? [] as $edge) {
                    $usedEdges[json_encode($edge)] = $edge;
                    $queue[] = [$edge['to'], $edge['kind'].':'.$edge['source']];
                }
            }
        }
    } catch (\RuntimeException $error) {
        $full = true;
        $failure = $error->getMessage();
    }
    $selectedServices = $selectedModules = [];
    if ($full) {
        $selectedServices = array_keys($serviceMap);
        $selectedModules = array_keys($moduleMap);
    } else {
        foreach (array_keys($reasons) as $node) {
            if (str_starts_with($node, 'module:')) {
                $key = substr($node, 7);
                $selectedModules[] = $key;
                $selectedServices[] = $moduleMap[$key];
            } elseif (str_starts_with($node, 'service:')) {
                $selectedServices[] = substr($node, 8);
            }
        }
    }
    sort($paths);
    sort($selectedModules);
    $selectedServices = array_values(array_unique($selectedServices));
    sort($selectedServices);
    ksort($reasons);
    $limitations[] = 'Advisory only; existing services/modules and gate/CI outcomes remain authoritative.';
    $limitations[] = 'Declarations cannot prove undeclared dynamic dependencies; widen qualification for ambiguous changes.';
    $limitations[] = 'Generated architecture metadata remains global; no semantic narrowing is inferred.';
    if ($scope === 'task') {
        $limitations[] = 'Worktree snapshot includes tracked/untracked changes; ignored private sources need vendor freshness checks.';
    }

    return ['advisory_only' => true, 'scope' => $scope, 'baseline' => $base, 'candidate' => $head ?? ($scope === 'task' ? 'worktree' : null),
        'topology_fingerprints' => ['baseline' => $baseSnapshot['fingerprint'] ?? null, 'candidate' => $candidateSnapshot['fingerprint'] ?? null],
        'changed_paths' => $paths, 'full' => $full, 'full_reason' => $failure,
        'services' => $selectedServices, 'modules' => $selectedModules,
        'contours' => $selectedServices === [] ? [] : ['service:boot', 'service:component', 'service:container', 'module:unit', 'module:application', 'module:integration'],
        'reasons' => $reasons, 'edges' => array_values($usedEdges), 'limitations' => $limitations];
}
