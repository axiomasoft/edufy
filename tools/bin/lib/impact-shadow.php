<?php

declare(strict_types=1);

namespace EdufyTools;

require_once __DIR__.'/ast-facts.php';

/** Contract reads use the same snapshots as path selection. */
function impactContractJson(string $root, ?string $commit, string $path): mixed
{
    if (! ledgerRegularFile($root, $commit, $path)) {
        return null;
    }
    $bytes = $commit === null ? @file_get_contents($root.'/'.$path) : impactShadowGit($root, ['show', $commit.':'.$path]);

    return $bytes === false ? null : json_decode($bytes);
}

/** @return array{object, array<string, object>} */
function impactContractCatalog(string $root, ?string $commit, string $owner): array
{
    $catalog = impactContractJson($root, $commit, "contracts/{$owner}/http/v1/operations.json");
    if (! $catalog instanceof \stdClass || ($catalog->owner ?? null) !== $owner || ! is_array($catalog->operations ?? null)) {
        throw new \RuntimeException('unparseable-or-added');
    }
    $operations = [];
    foreach ($catalog->operations as $operation) {
        $id = $operation->id ?? null;
        if (! is_string($id) || ! str_starts_with($id, $owner.'.') || isset($operations[$id])
            || property_exists($operation, 'ports') && ! is_array($operation->ports)) {
            throw new \RuntimeException('unparseable-or-added');
        }
        $operations[$id] = $operation;
    }
    unset($catalog->operations);

    return [$catalog, $operations];
}

/** Resolve repository schema URIs without consulting the network. */
function impactSchemaPath(string $reference, string $directory): string
{
    if (str_starts_with($reference, 'https://contracts.edufy.internal/')) {
        $reference = 'contracts/'.substr($reference, strlen('https://contracts.edufy.internal/'));
    } else {
        $reference = $directory.'/'.$reference;
    }
    if (preg_match('#^[A-Za-z0-9_./-]+\.json$#D', $reference) !== 1) {
        throw new \RuntimeException('unresolvable schema reference');
    }
    $parts = [];
    foreach (explode('/', $reference) as $part) {
        if ($part === '..') {
            array_pop($parts);
        } elseif ($part !== '' && $part !== '.') {
            $parts[] = $part;
        }
    }

    return implode('/', $parts);
}

function impactSchemaRefs(mixed $value, string $path, array &$references, bool $resourceRoot = true): void
{
    if ($value instanceof \stdClass) {
        if (property_exists($value, '$id') && (! $resourceRoot || ! is_string($value->{'$id'})
            || impactSchemaPath($value->{'$id'}, dirname($path)) !== $path)) {
            throw new \RuntimeException('unsupported schema resource identifier');
        }
        foreach (['$ref', '$dynamicRef', '$recursiveRef'] as $key) {
            if (property_exists($value, $key)) {
                if ($key !== '$ref' || ! is_string($value->{$key}) || $value->{$key} === '') {
                    throw new \RuntimeException('unresolvable schema reference');
                }
                $references[] = $value->{$key};
            }
        }
    }
    if (is_array($value) || $value instanceof \stdClass) {
        foreach ($value as $child) {
            impactSchemaRefs($child, $path, $references, false);
        }
    }
}

function impactSchemaFragment(mixed $document, string $fragment): void
{
    $fragment = rawurldecode($fragment);
    if ($fragment === '') {
        return;
    }
    if (! str_starts_with($fragment, '/')) {
        throw new \RuntimeException('unsupported schema anchor');
    }
    foreach (explode('/', substr($fragment, 1)) as $token) {
        $token = str_replace(['~1', '~0'], ['/', '~'], $token);
        $properties = (array) $document;
        if ((! is_object($document) && ! is_array($document)) || ! array_key_exists($token, $properties)) {
            throw new \RuntimeException('unresolvable schema fragment');
        }
        $document = $properties[$token];
    }
}

function impactVisitSchema(string $root, ?string $commit, string $owner, string $path, string $fragment, array &$documents, array &$visited): void
{
    $private = "contracts/{$owner}/http/v1/";
    $shared = str_starts_with($path, 'contracts/_shared/');
    if (! $shared && ! str_starts_with($path, $private)) {
        throw new \RuntimeException('cross-owner schema reference');
    }
    $document = $documents[$path] ??= impactContractJson($root, $commit, $path);
    if (! $document instanceof \stdClass && ! is_bool($document)) {
        throw new \RuntimeException('unreadable schema');
    }
    impactSchemaFragment($document, $fragment);
    if (isset($visited[$path])) {
        return;
    }
    $visited[$path] = true;
    if ($shared) {
        return;
    }
    $references = [];
    impactSchemaRefs($document, $path, $references);
    foreach ($references as $reference) {
        [$file, $pointer] = array_pad(explode('#', $reference, 2), 2, '');
        $target = $file === '' ? $path : impactSchemaPath($file, dirname($path));
        impactVisitSchema($root, $commit, $owner, $target, $pointer, $documents, $visited);
    }
}

/** @return array<string, array<string, true>> operation IDs indexed by schema path */
function impactContractSchemaUsers(string $root, ?string $commit, string $owner, array $operations): array
{
    $directory = "contracts/{$owner}/http/v1";
    $documents = $users = [];
    foreach ($operations as $id => $operation) {
        $references = [];
        foreach (['request', 'request_schema', 'responses', 'response_schemas', 'schema'] as $key) {
            if (! property_exists($operation, $key)) {
                continue;
            }
            foreach ((array) $operation->{$key} as $reference) {
                if (! is_string($reference) || $reference === '') {
                    throw new \RuntimeException('invalid operation schema reference');
                }
                $references[] = $reference;
            }
        }
        $visited = [];
        foreach ($references as $reference) {
            [$file, $pointer] = array_pad(explode('#', $reference, 2), 2, '');
            $path = impactSchemaPath($file, $directory);
            if ($file === basename($file)) {
                $nested = $directory.'/schemas/'.$file;
                if (ledgerRegularFile($root, $commit, $nested)) {
                    if (ledgerRegularFile($root, $commit, $path)) {
                        throw new \RuntimeException('ambiguous schema location');
                    }
                    $path = $nested;
                }
            }
            impactVisitSchema($root, $commit, $owner, $path, $pointer, $documents, $visited);
        }
        foreach ($visited as $path => $_) {
            $users[$path][$id] = true;
        }
    }

    return $users;
}

/** Find contract owners referencing schemas from outside the owner's HTTP catalog. */
function impactSchemaExternalOwners(string $root, ?string $commit, string $directory): array
{
    if ($commit === null) {
        $paths = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/contracts', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile()) {
                $paths[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    } else {
        $matches = impactShadowGit($root, ['grep', '-l', '-z', '-F', '-e', 'http', '-e', '\\u', '-e', '\\/',
            $commit, '--', 'contracts'], allowNoMatches: true);
        $paths = array_map(static fn (string $match): string => substr($match, strlen($commit) + 1), explode("\0", $matches));
    }
    $owners = [];
    foreach ($paths as $path) {
        if (! str_ends_with($path, '.json') || str_starts_with($path, $directory.'/')) {
            continue;
        }
        $document = impactContractJson($root, $commit, $path);
        $values = new \RecursiveIteratorIterator(new \RecursiveArrayIterator((array) $document));
        foreach ($values as $value) {
            if (! is_string($value) || ! str_contains($value, 'http')) {
                continue;
            }
            $reference = explode('#', $value, 2)[0];
            if (str_starts_with($reference, 'https://contracts.edufy.internal/') || preg_match('#^\.{1,2}/[A-Za-z0-9_./-]+\.json$#D', $reference)) {
                if (str_starts_with(impactSchemaPath($reference, dirname($path)), $directory.'/')) {
                    $owners[explode('/', $path, 3)[1]] = true;
                    break;
                }
            }
        }
    }

    return $owners;
}

/** Gather baseline and candidate declarations so removed consumers are still considered. */
function impactContractManifests(string $root, ?string $commit): array
{
    $paths = $commit === null
        ? array_map(static fn (string $path): string => substr($path, strlen($root) + 1), glob($root.'/apps/*/service.json') ?: [])
        : explode("\0", impactShadowGit($root, ['ls-tree', '-r', '-z', '--name-only', $commit, '--', 'apps']));
    $services = [];
    foreach ($paths as $path) {
        if (preg_match('#^apps/([a-z][a-z0-9]*)/service\.json$#D', $path, $match) !== 1) {
            continue;
        }
        $manifest = impactContractJson($root, $commit, $path);
        if (($manifest->id ?? null) !== $match[1]
            || ! (isset($manifest->provides, $manifest->consumes) && is_object($manifest->provides) && is_object($manifest->consumes))) {
            throw new \RuntimeException('invalid service manifest');
        }
        foreach ([$manifest->provides, $manifest->consumes] as $declaration) {
            impactShadowStrings($declaration->http ?? null, $path);
            impactShadowStrings($declaration->events ?? null, $path);
        }
        $services[$match[1]] = $manifest;
    }

    return $services;
}

function impactContractFacts(string $root, ?string $head, string $service, array $modules): array
{
    $path = "architecture/generated/ast-facts/{$service}.json";
    try {
        $graph = impactContractJson($root, $head, $path);
        if ($graph === null) {
            return [null, 'missing-or-unparseable'];
        }
        if (! $graph instanceof \stdClass || ($graph->schema_version ?? null) !== 'edufy.ast-facts.v1' || ($graph->service ?? null) !== $service
            || ($graph->modules ?? null) !== $modules) {
            return [null, 'invalid-metadata'];
        }
        if (($graph->coverage->status ?? null) !== 'complete' || ($graph->coverage->gaps ?? []) !== []) {
            return [null, 'partial-or-gaps'];
        }
        $sections = ['wire_handlers', 'call_edges', 'container_bindings'];
        if (property_exists($graph, 'wire_calls')) {
            $sections[] = 'wire_calls';
        }
        foreach ($sections as $section) {
            if (! is_array($graph->{$section} ?? null) || array_filter($graph->{$section}, static fn (mixed $row): bool => ! is_object($row))) {
                return [null, 'invalid-section'];
            }
        }
        foreach ($graph->call_edges as $edge) {
            foreach (['from', 'to', 'file', 'kind'] as $field) {
                if (! is_string($edge->{$field} ?? null) || trim($edge->{$field}) === '') {
                    return [null, 'invalid-call-edge'];
                }
            }
            if (! is_int($edge->line ?? null) || $edge->line < 1 || ! is_bool($edge->commit_boundary ?? null)) {
                return [null, 'invalid-call-edge'];
            }
        }
        if ($head !== null) {
            // The freshness helper hashes live files. Establish that its inputs also represent the requested commit.
            $manifest = astFactsManifest("{$root}/apps/{$service}/service.json");
            $inputs = array_values(astFactsSourceRoots($root, buildVendorMirrorMap($root, $manifest)));
            array_push($inputs, "apps/{$service}/service.json", "apps/{$service}/composer.json", "apps/{$service}/composer.lock",
                'tools/composer.lock', 'tools/phpstan/ast-facts.neon', ":(glob)modules/{$service}/*/composer.json");
            // A tracked PHP file can disappear along with its entire live source directory.
            $trackedPhp = [":(glob)apps/{$service}/**/*.php", ":(glob)modules/{$service}/**/*.php"];
            if (impactShadowGit($root, ['diff', '--no-ext-diff', '--name-only', $head, '--', ...$inputs, ...$trackedPhp]) !== ''
                || impactShadowGit($root, ['ls-files', '--others', '--', ...$inputs]) !== '') {
                return [null, 'snapshot-mismatch'];
            }
            $current = astFactsFingerprints($root, $service);
            foreach ($current as $key => $hash) {
                if (($graph->fingerprints->{$key} ?? null) !== $hash) {
                    return [null, 'stale'];
                }
            }

            return [$graph, null];
        }

        return astFactsFreshness($root, $service)['status'] === 'fresh' ? [$graph, null] : [null, 'stale'];
    } catch (\Throwable) {
        return [null, 'unreadable-inputs'];
    }
}

function impactContractModule(mixed $file, string $service, array $modules): ?string
{
    return is_string($file) && preg_match('#^modules/([^/]+)/([^/]+)/#', $file, $match) === 1
        && $match[1] === $service && in_array($match[2], $modules, true) ? $match[2] : null;
}

/** Match operation IDs on explicit consumer facts, including call-edge symbols. */
function impactContractFactReferences(object $fact, string $id): bool
{
    foreach (['operation_id', 'operation', 'from', 'to', 'abstract', 'concrete'] as $key) {
        if (($fact->{$key} ?? null) === $id) {
            return true;
        }
    }

    return in_array($id, (array) ($fact->operation_ids ?? []), true);
}

function impactValidOperationId(mixed $id): bool
{
    return is_string($id) && preg_match('/^[a-z][a-z0-9_]*(?:[.-][a-z0-9_]+)+$/D', $id) === 1;
}

function impactWireOperationIdsKnown(object $fact): bool
{
    if (property_exists($fact, 'operation_ids')) {
        $ids = $fact->operation_ids;

        return is_array($ids) && array_is_list($ids) && $ids !== []
            && count(array_filter($ids, __NAMESPACE__.'\\impactValidOperationId')) === count($ids);
    }

    return impactValidOperationId($fact->operation_id ?? null) || impactValidOperationId($fact->operation ?? null);
}

/** Literal WireClient arguments keyed by source line. Ambiguous and dynamic calls map to null. */
function impactWireLiteralCalls(string $root, string $file): array
{
    if (! ledgerRegularFile($root, null, $file)) {
        return [];
    }
    $bytes = @file_get_contents($root.'/'.$file);

    return $bytes === false ? [] : impactSourceLiteralCalls($bytes);
}

function impactSourceLiteralCalls(string $bytes, bool $nullsafeOnly = false): array
{
    $tokens = array_values(array_filter(\PhpToken::tokenize($bytes), static fn (\PhpToken $token): bool => ! $token->isIgnorable()));
    $calls = [];
    $operators = $nullsafeOnly ? [T_NULLSAFE_OBJECT_OPERATOR] : [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
    foreach ($tokens as $index => $token) {
        if (! in_array($token->id, $operators, true) || strcasecmp($tokens[$index + 1]->text ?? '', 'call') !== 0
            || ($tokens[$index + 2]->text ?? null) !== '(') {
            continue;
        }
        $argument = $index + 3;
        if (($tokens[$argument]->text ?? null) === 'operationId' && ($tokens[$argument + 1]->text ?? null) === ':') {
            $argument += 2;
        }
        $literal = $tokens[$argument] ?? null;
        $calls[$token->line] = ! array_key_exists($token->line, $calls) && $literal?->id === T_CONSTANT_ENCAPSED_STRING
            && in_array($tokens[$argument + 1]->text ?? null, [',', ')'], true)
            && impactValidOperationId(substr($literal->text, 1, -1))
            ? substr($literal->text, 1, -1) : null;
    }

    return $calls;
}

/** A nullsafe method call can be absent even from a complete call-edge graph. */
function impactHasNullsafeCall(string $root, string $service): bool
{
    $manifest = astFactsManifest("{$root}/apps/{$service}/service.json");
    foreach (astFactsSourceRoots($root, buildVendorMirrorMap($root, $manifest)) as $directory) {
        foreach (astFactsPhpFiles($root.'/'.$directory) as $file) {
            $source = file_get_contents($file);
            if ($source === false) {
                throw new \RuntimeException('cannot read consumer source');
            }
            if (str_contains($source, '?->') && impactSourceLiteralCalls($source, nullsafeOnly: true) !== []) {
                return true;
            }
        }
    }

    return false;
}

/** Shared per-path selection for the authoritative CLI and advisory topology. */
final class ImpactContractSelection
{
    private array $catalogs = [];

    private array $schemaUsers = [];

    private array $externalSchemaOwners = [];

    private array $wireCalls = [];

    private array $nullsafeCalls = [];

    private array $facts = [];

    private ?array $manifests = null;

    public function __construct(
        private string $root,
        private ?string $base,
        private ?string $head,
        private array $services,
        private array $consumers,
    ) {}

    public function select(string $path, string $owner): array
    {
        $whole = $modules = $narrowed = $fallbacks = [];
        $directory = "contracts/{$owner}/http/v1";
        $catalog = $path === $directory.'/operations.json';
        $schema = preg_match('#^(?:schemas/(?:[^/]+/)*[^/]+\.json|[^/]+\.schema\.json)$#D', substr($path, strlen($directory) + 1)) === 1
            && str_starts_with($path, $directory.'/');
        $potential = $this->consumers[$owner] ?? [];
        $portConsumers = [];
        $broaden = static function (string $reason) use (&$potential, &$portConsumers, $owner): array {
            return ['broad' => true, 'whole' => [$owner => true] + $potential + $portConsumers, 'modules' => [], 'narrowed' => [], 'fallbacks' => [$reason]];
        };
        $externalOwners = [];
        if ($schema) {
            try {
                $snapshots = $this->base === null ? [$this->head] : [$this->base, $this->head];
                foreach ($snapshots as $index => $commit) {
                    $externalOwners += $this->externalSchemaOwners[$owner][$index] ??= impactSchemaExternalOwners($this->root, $commit, $directory);
                }
                unset($externalOwners[$owner]);
                if ($externalOwners !== []) {
                    return ['full' => true, 'whole' => [], 'modules' => [], 'narrowed' => [],
                        'fallbacks' => ["contract-fallback-cross-owner-schema:{$path}"]];
                }
            } catch (\RuntimeException) {
                return ['full' => true, 'whole' => [], 'modules' => [], 'narrowed' => [],
                    'fallbacks' => ["contract-fallback-unreadable-schema-users:{$path}"]];
            }
        }
        if ($this->base === null) {
            return $broaden($catalog || $schema ? "contract-fallback-no-base-diff:{$owner}" : "contract-fallback-unsupported-path:{$path}");
        }
        try {
            $this->manifests ??= [impactContractManifests($this->root, $this->base), impactContractManifests($this->root, $this->head)];
            $potential = [];
            foreach ($this->manifests as $manifests) {
                $events = (array) ($manifests[$owner]->provides->events ?? []);
                foreach ($manifests as $service => $manifest) {
                    $http = (array) ($manifest->consumes->http ?? []);
                    if ($service !== $owner && isset($this->services[$service]) && (array_filter($http, static fn (string $id): bool => str_starts_with($id, $owner.'.'))
                        || array_intersect($events, (array) ($manifest->consumes->events ?? [])))) {
                        $potential[$service] = true;
                    }
                }
            }
        } catch (\RuntimeException) {
            return ['broad' => true, 'whole' => array_fill_keys(array_keys($this->services), true), 'modules' => [], 'narrowed' => [],
                'fallbacks' => ["contract-fallback-unreadable-topology:{$owner}"]];
        }
        if (! $catalog && ! $schema) {
            return $broaden("contract-fallback-unsupported-path:{$path}");
        }
        try {
            [[$beforeTop, $before], [$afterTop, $after]] = $this->catalogs[$owner] ??= [
                impactContractCatalog($this->root, $this->base, $owner), impactContractCatalog($this->root, $this->head, $owner),
            ];
        } catch (\RuntimeException) {
            return $broaden("contract-fallback-unparseable-or-added:{$owner}");
        }
        foreach ($before + $after as $id => $_) {
            foreach ([$before[$id] ?? null, $after[$id] ?? null] as $operation) {
                foreach ($operation->ports ?? [] as $port) {
                    $service = $port->consumer_service ?? null;
                    if (is_string($service) && isset($this->services[$service]) && $service !== $owner) {
                        $portConsumers[$service] = true;
                    }
                }
            }
        }
        $canonical = static fn (mixed $value): string => json_encode(contextSorted($value), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        if ($canonical($beforeTop) !== $canonical($afterTop)) {
            return $broaden("contract-fallback-toplevel-changed:{$owner}");
        }
        if ($catalog) {
            $ids = array_filter(array_keys($before + $after), static fn (string $id): bool => $canonical($before[$id] ?? null) !== $canonical($after[$id] ?? null));
            if ($ids === []) {
                return ['whole' => [$owner => true], 'modules' => [], 'narrowed' => [], 'fallbacks' => []];
            }
        } else {
            try {
                $ids = [];
                foreach ([[$this->base, $before], [$this->head, $after]] as $index => [$commit, $operations]) {
                    $users = $this->schemaUsers[$owner][$index] ??= impactContractSchemaUsers($this->root, $commit, $owner, $operations);
                    $ids += $users[$path] ?? [];
                    $visited = $documents = [];
                    if (isset($this->externalSchemaOwners[$owner][$index][$owner])) {
                        throw new \RuntimeException('schema used outside HTTP catalog');
                    }
                    if (impactContractJson($this->root, $commit, $path) !== null) {
                        impactVisitSchema($this->root, $commit, $owner, $path, '', $documents, $visited);
                        if (array_filter(array_keys($visited), static fn (string $file): bool => str_starts_with($file, 'contracts/_shared/'))) {
                            throw new \RuntimeException('schema depends on a shared fragment');
                        }
                    }
                }
                $ids = array_keys($ids);
                if ($ids === []) {
                    throw new \RuntimeException('unmapped schema');
                }
            } catch (\RuntimeException) {
                return $broaden("contract-fallback-shared-or-unmapped-schema:{$path}");
            }
        }
        $ownerModules = $this->services[$owner]['modules'] ?? [];
        [$graph, $problem] = $this->facts[$owner] ??= impactContractFacts($this->root, $this->head, $owner, $ownerModules);
        if ($problem !== null) {
            return $broaden("contract-fallback-incomplete-graph:{$owner}:{$problem}");
        }
        foreach ($ids as $id) {
            $handlers = array_values(array_filter($graph->wire_handlers, static fn (mixed $row): bool => ($row->operation_id ?? null) === $id));
            $handler = count($handlers) === 1 && ($handlers[0]->resolution ?? 'resolved') === 'resolved'
                ? impactContractModule($handlers[0]->file ?? null, $owner, $ownerModules) : null;
            $ports = [];
            foreach ([$before[$id] ?? null, $after[$id] ?? null] as $operation) {
                foreach ($operation->ports ?? [] as $port) {
                    $service = $port->consumer_service ?? null;
                    $module = $port->consumer_module ?? null;
                    if (! is_string($service) || ! isset($this->services[$service]) || ! is_string($module)) {
                        return $broaden("contract-fallback-invalid-port:{$id}");
                    }
                    $ports[$service][$module] = true;
                }
            }
            $pairs = [];
            $operationFallback = $handler === null;
            if ($handler === null) {
                $whole[$owner] = true;
                $fallbacks[] = "contract-fallback-unmapped-handler:{$id}";
            } else {
                $modules[$owner][$handler][] = "contract-operation-owner:{$id}:{$handler}";
            }
            foreach ($potential + $ports as $service => $_) {
                $registered = $this->services[$service]['modules'] ?? [];
                [$consumerGraph, $problem] = $this->facts[$service] ??= impactContractFacts($this->root, $this->head, $service, $registered);
                $consumed = $ports[$service] ?? [];
                $declared = false;
                foreach ($this->manifests as $manifests) {
                    $declared = $declared || in_array($id, (array) ($manifests[$service]->consumes->http ?? []), true);
                }
                if ($problem === null) {
                    try {
                        if ($this->nullsafeCalls[$service] ??= impactHasNullsafeCall($this->root, $service)) {
                            $problem = 'unresolved-wire-call';
                        }
                    } catch (\RuntimeException) {
                        $problem = 'unreadable-inputs';
                    }
                }
                if ($problem === null) {
                    $unresolved = [];
                    foreach ([$consumerGraph->call_edges, $consumerGraph->wire_calls ?? [], $consumerGraph->container_bindings] as $facts) {
                        foreach ($facts as $fact) {
                            $references = is_object($fact) && impactContractFactReferences($fact, $id);
                            $module = impactContractModule($fact->file ?? null, $service, $registered);
                            if (! $references && is_string($fact->to ?? null) && strtolower($fact->to) === 'edufy\\wire\\client\\wireclient::call'
                                && ! impactWireOperationIdsKnown($fact)) {
                                if (! is_string($fact->file ?? null) || ! is_int($fact->line ?? null)) {
                                    $problem = 'unmapped-call';

                                    continue;
                                }
                                $literals = $this->wireCalls[$fact->file] ??= impactWireLiteralCalls($this->root, $fact->file);
                                $literal = $literals[$fact->line] ?? null;
                                if ($literal === null) {
                                    $unresolved[$module ?? ''] = true;
                                }
                                $references = $literal === $id;
                            }
                            if ($references) {
                                if ($module === null) {
                                    $problem = 'unmapped-call';
                                } else {
                                    $consumed[$module] = true;
                                }
                            }
                        }
                    }
                    if (array_diff_key($unresolved, $consumed) !== []) {
                        $problem = 'unresolved-wire-call';
                    }
                }
                if ($registered === [] && ($declared || $consumed !== [] || $problem === 'unmapped-call')) {
                    $whole[$service] = true;
                    if ($problem === 'unmapped-call') {
                        $problem = null;
                    }
                } elseif ($problem === null && (array_diff(array_keys($consumed), $registered) !== [] || $declared && $consumed === [])) {
                    $problem = 'unmapped-consumer';
                }
                if ($problem !== null) {
                    $whole[$service] = true;
                    $fallbacks[] = "contract-fallback-incomplete-graph:{$service}:{$problem}";
                    $operationFallback = true;

                    continue;
                }
                foreach (array_keys($consumed) as $module) {
                    $pairs[] = "{$service}:{$module}";
                    $modules[$service][$module][] = "contract-operation-consumer:{$id}:{$module}";
                }
            }
            if (! $operationFallback) {
                sort($pairs, SORT_STRING);
                $narrowed[$id] = ['operation_id' => $id, 'owner' => "{$owner}:{$handler}", 'consumers' => $pairs, 'graph_status' => 'complete'];
            }
        }

        return compact('whole', 'modules', 'narrowed', 'fallbacks');
    }
}

/** Read Git inputs without shell interpolation. */
function impactShadowGit(string $root, array $arguments, bool $allowNoMatches = false): string
{
    $process = proc_open(['git', '-C', $root, ...$arguments], [0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new \RuntimeException('cannot start Git input reader');
    }
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    if ($exit !== 0 && ! ($allowNoMatches && $exit === 1) || $result === false) {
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

function impactShadow(string $root, array $args, array $opts, array $legacyPaths, array $legacyServices, ?array $ledgerComparison, array $consumers): array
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
    $reasons = $usedEdges = $limitations = $narrowedOperations = $fallbacks = [];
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
            $contractSelection = new ImpactContractSelection($root, isset($args[0]) ? $base : null, $head, $serviceMap, $consumers);
            foreach ($paths as $path) {
                $segments = explode('/', $path);
                if ($path === 'architecture/ledger/test-migration.json' && $nativeOwners !== null) {
                    foreach ($nativeOwners as [$id, $module]) {
                        $queue[] = ['module:'.$id.':'.$module, 'native-ledger:'.$path];
                    }
                } elseif (in_array($path, GLOBAL_ROOT_FILES, true) || array_filter(GLOBAL_PREFIXES, static fn (string $prefix): bool => str_starts_with($path, $prefix)) !== []) {
                    if (str_starts_with($path, 'contracts/_shared/')) {
                        $fallbacks[] = "contract-fallback-shared-path:{$path}";
                    }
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
                    $contract = $contractSelection->select($path, $segments[1]);
                    $narrowedOperations += $contract['narrowed'];
                    array_push($fallbacks, ...$contract['fallbacks']);
                    if ($contract['full'] ?? false) {
                        $full = true;
                        $failure ??= $contract['fallbacks'][0];
                    }
                    foreach ($contract['whole'] as $id => $_) {
                        if ($contract['broad'] ?? false) {
                            $queue[] = ['service:'.$id, 'contract-fallback:'.$path];

                            continue;
                        }
                        $reasons['service:'.$id][] = 'contract-owner:'.$path;
                        foreach ($serviceMap[$id]['modules'] ?? [] as $module) {
                            $reasons["module:{$id}:{$module}"][] = 'whole-service:'.$id;
                        }
                    }
                    foreach ($contract['modules'] as $id => $hits) {
                        foreach ($hits as $module => $moduleReasons) {
                            $node = "module:{$id}:{$module}";
                            $reasons[$node] = [...($reasons[$node] ?? []), ...$moduleReasons];
                        }
                    }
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
    $limitations[] = 'Changes to generated architecture metadata require global qualification.';
    if ($scope === 'task') {
        $limitations[] = 'Worktree snapshot includes tracked/untracked changes; ignored private sources need vendor freshness checks.';
    }

    ksort($narrowedOperations, SORT_STRING);

    return ['advisory_only' => true, 'scope' => $scope, 'baseline' => $base, 'candidate' => $head ?? ($scope === 'task' ? 'worktree' : null),
        'topology_fingerprints' => ['baseline' => $baseSnapshot['fingerprint'] ?? null, 'candidate' => $candidateSnapshot['fingerprint'] ?? null],
        'changed_paths' => $paths, 'full' => $full, 'full_reason' => $failure,
        'services' => $selectedServices, 'modules' => $selectedModules,
        'narrowed_operations' => array_values($narrowedOperations), 'fallbacks' => array_values(array_unique($fallbacks)),
        'contours' => $selectedServices === [] ? [] : ['service:boot', 'service:component', 'service:container', 'module:unit', 'module:application', 'module:integration'],
        'reasons' => $reasons, 'edges' => array_values($usedEdges), 'limitations' => $limitations];
}
