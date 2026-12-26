<?php

declare(strict_types=1);

// Focused exporter tests: disposable metadata copy, no vendor, database, .env or workspace-wide gates.
require __DIR__.'/../bin/lib/workspace.php';

use function EdufyTools\encodeJson;
use function EdufyTools\readJson;
use function EdufyTools\root;

$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$workspace = root().'/storage/hybrid/contracts-export-'.bin2hex(random_bytes(8));
$put = static function (string $path, string $content) use ($workspace): void {
    $file = $workspace.'/'.$path;
    if (! is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    if (file_put_contents($file, $content) !== strlen($content)) {
        throw new RuntimeException('cannot write '.$file);
    }
};
$run = static function (array $arguments) use ($workspace): array {
    $process = proc_open([PHP_BINARY, $workspace.'/tools/bin/contracts', 'export', ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workspace);
    if (! is_resource($process)) {
        throw new RuntimeException('cannot run exporter');
    }
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output.$errors];
};
$snapshot = static function () use ($workspace): array {
    $files = array_merge(glob($workspace.'/contracts/*/http/v1/openapi.generated.json') ?: [],
        glob($workspace.'/contracts/*/events/asyncapi.generated.json') ?: []);
    $out = [];
    foreach ($files as $file) {
        $out[substr($file, strlen($workspace) + 1)] = file_get_contents($file);
    }
    ksort($out);

    return $out;
};
$sortedKeys = static function (mixed $value) use (&$sortedKeys): bool {
    if ($value instanceof stdClass) {
        $keys = array_keys(get_object_vars($value));
        $sorted = $keys;
        sort($sorted, SORT_STRING);
        if ($keys !== $sorted) {
            return false;
        }
    }
    if (is_array($value) || $value instanceof stdClass) {
        foreach ($value as $child) {
            if (! $sortedKeys($child)) {
                return false;
            }
        }
    }

    return true;
};
$cleanup = static function (string $path) use (&$cleanup): void {
    foreach (new FilesystemIterator($path) as $entry) {
        $entry->isDir() ? $cleanup($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($path);
};

try {
    foreach (['tools/bin/contracts', 'tools/bin/lib/workspace.php', 'tools/bin/lib/unavailable-capabilities.php', 'tools/bin/lib/contract-source.php',
        ...glob(root().'/apps/*/service.json'),
        ...glob(root().'/contracts/*/http/v1/operations.json'),
        ...glob(root().'/contracts/*/events/*/v*.schema.json')] as $file) {
        $relative = str_starts_with($file, root().'/') ? substr($file, strlen(root()) + 1) : $file;
        $put($relative, file_get_contents(root().'/'.$relative));
    }

    foreach ([[], ['--write', '--check'], ['--write=false'], ['--check=false'], ['--write', '--owner=school']] as $args) {
        [$exit, $output] = $run($args);
        $expect($exit === 64 && str_contains($output, 'export --write|--check'), 'usage '.implode(' ', $args));
    }
    [$exit, $output] = $run(['--check']);
    $expect($exit === 1 && str_contains($output, 'export drift:') && $snapshot() === [], 'missing documents fail without writes');
    [$exit, $output] = $run(['--write']);
    $expect($exit === 0, 'initial export succeeds without vendor: '.$output);
    $emptyPortsFile = 'contracts/commerce/http/v1/operations.json';
    $emptyPortsSource = readJson($workspace.'/'.$emptyPortsFile);
    $emptyPortsIndex = array_search([], array_column($emptyPortsSource['operations'], 'ports'), true);
    $emptyPortsBaseline = $emptyPortsSource;
    $seededEmptyPorts = false;
    if ($emptyPortsIndex === false) {
        $emptyPortsIndex = array_key_first($emptyPortsSource['operations']);
        $expect($emptyPortsIndex !== null, 'commerce catalog has an operation to seed with no consumers');
        $emptyPortsBaseline['operations'][$emptyPortsIndex]['ports'] = [];
        $put($emptyPortsFile, encodeJson($emptyPortsBaseline));
        [$exit, $output] = $run(['--write']);
        $expect($exit === 0, 'seeded empty consumer list exports: '.$output);
        $seededEmptyPorts = true;
    }
    $withoutPorts = $emptyPortsBaseline;
    unset($withoutPorts['operations'][$emptyPortsIndex]['ports']);
    $put($emptyPortsFile, encodeJson($withoutPorts));
    $before = $snapshot();
    [$exit, $output] = $run(['--check']);
    $expect($exit === 0 && ! str_contains($output, 'Warning') && $snapshot() === $before, 'absent ports export exactly as an empty consumer list');
    $withoutPorts['operations'][$emptyPortsIndex]['ports'] = null;
    $put($emptyPortsFile, encodeJson($withoutPorts));
    [$exit, $output] = $run(['--write']);
    $expect($exit === 1 && str_contains($output, 'ports must be a list') && $snapshot() === $before, 'explicit null ports fail before generated writes');
    $put($emptyPortsFile, encodeJson($emptyPortsSource));
    if ($seededEmptyPorts) {
        [$exit, $output] = $run(['--write']);
        $expect($exit === 0, 'restored commerce operations export: '.$output);
    }
    $first = $snapshot();
    $owners = glob($workspace.'/contracts/*/http/v1/operations.json');
    $eventSources = glob($workspace.'/contracts/*/events/*/v*.schema.json');
    $eventOwners = array_unique(array_map(static fn (string $file): string => basename(dirname($file, 3)), $eventSources));
    $expect(count($first) === count($owners) + count($eventOwners)
        && ! is_dir($workspace.'/contracts/admin'), 'only owners with source contracts receive documents');

    $status202 = 0;
    foreach ($owners as $file) {
        $source = readJson($file);
        $owner = $source['owner'];
        $api = readJson(dirname($file).'/openapi.generated.json');
        $expect($api['openapi'] === '3.1.0'
            && $api['jsonSchemaDialect'] === 'https://json-schema.org/draft/2020-12/schema'
            && $api['info'] === ['title' => $owner.' internal API', 'version' => 'v1']
            && count($api['paths']) === count($source['operations']), $owner.' OpenAPI header and complete operation count');
        foreach ($source['operations'] as $operation) {
            $actual = $api['paths'][$operation['path']]['post'];
            $expect($actual['operationId'] === $operation['id']
                && $actual['requestBody']['content']['application/json']['schema']['$ref'] === $operation['request']
                && $actual['requestBody']['required'] === true, $operation['id'].' request');
            foreach ($operation['responses'] as $code => $reference) {
                $key = $code === 'error' ? 'default' : $code;
                $expect($actual['responses'][$key]['content']['application/json']['schema']['$ref'] === $reference
                    && $actual['responses'][$key]['description'] !== '', $operation['id'].' response '.$key);
                $status202 += (int) ($code === 202);
            }
            $consumers = array_values(array_unique(array_map(
                static fn (array $port): string => $port['consumer_service'].'/'.$port['consumer_module'], $operation['ports'] ?? [])));
            sort($consumers, SORT_STRING);
            $expect($actual['x-edufy-consumers'] === $consumers
                && $actual['x-edufy-kind'] === $operation['kind']
                && $actual['x-edufy-idempotent'] === $operation['idempotent']
                && $actual['x-edufy-timeout-class'] === $operation['timeout_class']
                && $actual['x-edufy-idempotency-retention-days'] === $operation['idempotency_retention_days']
                && $actual['x-edufy-status'] === $operation['status'], $operation['id'].' metadata');
        }
    }
    $expect($status202 === 4, 'all four asynchronous success codes remain 202');

    foreach ($eventSources as $file) {
        $owner = basename(dirname($file, 3));
        $source = readJson($file);
        $name = $source['properties']['name']['const'];
        $key = $name.'.v'.$source['properties']['version']['const'];
        $api = readJson(dirname($file, 2).'/asyncapi.generated.json');
        $channel = $api['channels'][$key];
        $message = $channel['messages'][$key];
        $consumers = [];
        foreach (glob($workspace.'/apps/*/service.json') as $manifest) {
            $service = readJson($manifest);
            if (in_array($name, $service['consumes']['events'], true)) {
                $consumers[] = $service['id'];
            }
        }
        if (array_key_exists('x-edufy-consumers', $source)) {
            $exact = $source['x-edufy-consumers'];
            $expect(is_array($exact) && array_is_list($exact)
                && array_filter($exact, static fn (mixed $id): bool => ! is_string($id)) === []
                && count(array_unique($exact)) === count($exact)
                && array_diff($exact, $consumers) === [], $key.' exact consumers are unique strings within service consumers');
            $consumers = $exact;
        }
        sort($consumers, SORT_STRING);
        $expect($api['asyncapi'] === '3.0.0'
            && $api['info'] === ['title' => $owner.' events', 'version' => 'v1']
            && $channel['address'] === $name && $channel['x-edufy-consumers'] === $consumers
            && $message['payload']['schemaFormat'] === 'application/schema+json;version=draft-2020-12'
            && realpath(dirname($file, 2).'/'.$message['payload']['schema']['$ref']) === realpath($file)
            && $api['operations'][$key] === ['action' => 'send', 'channel' => ['$ref' => '#/channels/'.$key],
                'messages' => [['$ref' => '#/channels/'.$key.'/messages/'.$key]]], $key.' AsyncAPI schema, consumers and send references');
    }
    foreach ($first as $file => $content) {
        $expect(str_ends_with($content, "\n") && ! str_contains($content, '\\/')
            && $sortedKeys(json_decode($content, false, 512, JSON_THROW_ON_ERROR)), $file.' sorted JSON and newline');
    }
    [$exit] = $run(['--check']);
    $expect($exit === 0 && $snapshot() === $first, 'clean check passes without writes');
    [$exit] = $run(['--write']);
    $expect($exit === 0 && $snapshot() === $first, 'repeated write is byte-identical');

    $operationsFile = 'contracts/notifications/http/v1/operations.json';
    $source = readJson($workspace.'/'.$operationsFile);
    foreach ($source['operations'] as &$operation) {
        $operation['ports'] = array_reverse([...$operation['ports'], ...$operation['ports']]);
    }
    unset($operation);
    $source['operations'] = array_reverse($source['operations']);
    $put($operationsFile, encodeJson(array_reverse($source, true)));
    [$exit] = $run(['--check']);
    $expect($exit === 0 && $snapshot() === $first, 'source order and duplicate consumer pairs do not cause drift');

    $target = 'contracts/notifications/http/v1/openapi.generated.json';
    $put($target, "{}\n");
    [$exit, $output] = $run(['--check']);
    $expect($exit === 1 && str_contains($output, 'notifications/http/v1/openapi.generated.json')
        && file_get_contents($workspace.'/'.$target) === "{}\n", 'changed document fails with path and stays untouched');
    [$exit] = $run(['--write']);
    $expect($exit === 0 && $snapshot() === $first, 'write repairs drift');

    $service = readJson($workspace.'/apps/notifications/service.json');
    $eventName = $service['consumes']['events'][0];
    $service['consumes']['events'] = array_values(array_diff($service['consumes']['events'], [$eventName]));
    $put('apps/notifications/service.json', encodeJson($service));
    [$exit] = $run(['--check']);
    $expect($exit === 1, 'service event consumption changes cause drift');
    [$exit] = $run(['--write']);
    $expect($exit === 0 && $snapshot() !== $first, 'write refreshes changed consumers');

    $event = 'contracts/notifications/events/notifications.crisis.inbox_delivered/v1.schema.json';
    $version2 = readJson($workspace.'/'.$event);
    $version2['properties']['version']['const'] = 2;
    $put(str_replace('/v1.', '/v2.', $event), encodeJson($version2));
    [$exit] = $run(['--write']);
    $async = readJson($workspace.'/contracts/notifications/events/asyncapi.generated.json');
    $expect($exit === 0 && count($async['channels']) === 2
        && isset($async['channels']['notifications.crisis.inbox_delivered.v2']), 'event versions get separate channels');
    unlink($workspace.'/'.$event);
    unlink($workspace.'/'.str_replace('/v1.', '/v2.', $event));
    $put('contracts/admin/http/v1/openapi.generated.json', "{}\n");
    [$exit, $output] = $run(['--check']);
    $expect($exit === 1 && str_contains($output, 'obsolete notifications/events/asyncapi.generated.json')
        && str_contains($output, 'obsolete admin/http/v1/openapi.generated.json'), 'stale owner and event documents fail check');
    [$exit] = $run(['--write']);
    $expect($exit === 0 && ! is_file($workspace.'/contracts/admin/http/v1/openapi.generated.json')
        && ! is_file($workspace.'/contracts/notifications/events/asyncapi.generated.json'), 'write removes obsolete documents');
    [$exit] = $run(['--check']);
    $expect($exit === 0, 'clean check passes after stale document removal');

    $put($operationsFile, '{invalid');
    $before = $snapshot();
    [$exit, $output] = $run(['--write']);
    $expect($exit === 1 && str_contains($output, 'export:') && $snapshot() === $before, 'invalid source fails before any generated writes');
    echo "contracts-export: {$passed} passed\n";
} finally {
    if (is_dir($workspace)) {
        $cleanup($workspace);
    }
}
