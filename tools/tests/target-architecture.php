<?php

declare(strict_types=1);

/**
 * php tools/tests/target-architecture.php [--section=a,b] [--list] [--json]
 *
 * Standalone structural checks, without Composer, a database or external commands.
 * --list prints selected section ids; --json applies to evaluation results.
 * Exit: 0 all selected sections pass, 1 violations, 64 invalid usage/specification.
 */

namespace EdufyTools;

use InvalidArgumentException;
use JsonException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

exit(main(array_slice($argv, 1), dirname(__DIR__, 2)));

function main(array $arguments, string $root): int
{
    try {
        [$requested, $list, $json] = parseArguments($arguments);
        $sections = loadSpecification($root.'/tools/tests/target-architecture.json');
        $selected = $requested ?? array_keys($sections);
        foreach ($selected as $id) {
            if (! array_key_exists($id, $sections)) {
                throw new InvalidArgumentException('Unknown section: '.$id);
            }
        }
    } catch (InvalidArgumentException|RuntimeException|JsonException $error) {
        fwrite(STDERR, 'target-architecture: '.$error->getMessage().PHP_EOL);

        return 64;
    }

    if ($list) {
        fwrite(STDOUT, implode(PHP_EOL, $selected).PHP_EOL);

        return 0;
    }

    $results = [];
    $failed = false;
    $operations = null;
    foreach ($selected as $id) {
        $violations = [];
        $lines = [];
        foreach ($sections[$id]['assert'] as $assertion) {
            $kind = $assertion['kind'];
            try {
                $errors = match ($kind) {
                    'apps_exact' => assertAppsExact($root, $assertion['value']),
                    'modules_exact' => assertModulesExact($root, $assertion['value']),
                    'path_exists' => assertPathExists($root, $assertion['paths']),
                    'path_absent' => assertPathAbsent($root, $assertion['paths']),
                    'ops_present' => assertOpsPresent($operations ??= operationIds($root), $assertion['ops']),
                    'ops_absent' => assertOpsAbsent($operations ??= operationIds($root), $assertion['ops']),
                    'events_present' => assertEventsPresent($root, $assertion['events']),
                    'handler_bound' => assertHandlerBound($root, $assertion['ops']),
                    'producer_test' => assertProducerTest($root, $assertion['ops']),
                    'grep_present', 'grep_absent' => assertGrep($root, $assertion),
                    'service_field' => assertServiceField($root, $assertion['field'], $assertion['expect']),
                    'passport_headings' => assertPassportHeadings($root, $assertion['headings'], $assertion['files']),
                };
            } catch (RuntimeException|JsonException $error) {
                $errors = [$error->getMessage()];
            }
            foreach ($errors as $error) {
                $violations[] = $kind.': '.$error;
            }
            foreach (array_slice($errors, 0, 10) as $error) {
                $lines[] = '  - '.$kind.': '.$error;
            }
        }
        $pass = $violations === [];
        $failed = $failed || ! $pass;
        $results[$id] = ['pass' => $pass, 'violations' => $violations];
        if (! $json) {
            fwrite(STDOUT, ($pass ? 'PASS ' : 'FAIL ').$id.' ('.$sections[$id]['item'].')'.PHP_EOL);
            foreach ($lines as $line) {
                fwrite(STDOUT, $line.PHP_EOL);
            }
        }
    }
    if ($json) {
        fwrite(STDOUT, json_encode(['sections' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR).PHP_EOL);
    }

    return $failed ? 1 : 0;
}

/** @return array{?list<string>, bool, bool} */
function parseArguments(array $arguments): array
{
    $selected = null;
    $list = false;
    $json = false;
    foreach ($arguments as $argument) {
        if ($argument === '--list') {
            $list = true;
        } elseif ($argument === '--json') {
            $json = true;
        } elseif (str_starts_with($argument, '--section=') && $selected === null) {
            $selected = array_values(array_unique(explode(',', substr($argument, 10))));
            if (in_array('', $selected, true)) {
                throw new InvalidArgumentException('--section requires comma-separated section ids.');
            }
        } else {
            throw new InvalidArgumentException('Usage: php tools/tests/target-architecture.php [--section=a,b] [--list] [--json]; invalid argument: '.$argument);
        }
    }

    return [$selected, $list, $json];
}

function loadSpecification(string $path): array
{
    $specification = readJson($path);
    $sections = $specification['sections'] ?? null;
    if (($specification['version'] ?? null) !== 1 || ! is_array($sections) || $sections === [] || array_is_list($sections)) {
        throw new InvalidArgumentException('Invalid specification: expected version 1 and named sections.');
    }
    $listFields = [
        'apps_exact' => 'value', 'modules_exact' => 'value',
        'path_exists' => 'paths', 'path_absent' => 'paths',
        'ops_present' => 'ops', 'ops_absent' => 'ops',
        'handler_bound' => 'ops', 'producer_test' => 'ops',
        'grep_present' => 'paths', 'grep_absent' => 'paths',
        'passport_headings' => 'headings',
    ];
    foreach ($sections as $id => $section) {
        if (! is_string($id) || ! is_array($section) || ! is_string($section['item'] ?? null)
            || ! is_array($section['assert'] ?? null) || ! array_is_list($section['assert']) || $section['assert'] === []) {
            throw new InvalidArgumentException('Invalid section: '.$id);
        }
        foreach ($section['assert'] as $assertion) {
            $kind = is_array($assertion) ? ($assertion['kind'] ?? null) : null;
            if (! is_string($kind) || (! isset($listFields[$kind]) && ! in_array($kind, ['events_present', 'service_field'], true))) {
                throw new InvalidArgumentException('Unknown assertion kind in '.$id.': '.json_encode($kind));
            }
            if (isset($listFields[$kind])) {
                requireStringList(
                    $assertion[$listFields[$kind]] ?? null,
                    $id.'.'.$kind.'.'.$listFields[$kind],
                    in_array($kind, ['apps_exact', 'modules_exact'], true),
                );
            }
            if ($kind === 'grep_present' || $kind === 'grep_absent') {
                if (! is_string($assertion['pattern'] ?? null)) {
                    throw new InvalidArgumentException('Missing pattern in '.$id.'.'.$kind);
                }
                regex($assertion['pattern']);
                // An empty exclusion list leaves the search intact; empty assertion lists do not.
                requireStringList($assertion['exclude'] ?? [], $id.'.'.$kind.'.exclude', true);
            }
            if ($kind === 'passport_headings' && ! is_string($assertion['files'] ?? null)) {
                throw new InvalidArgumentException('Missing files glob in '.$id.'.'.$kind);
            }
            if ($kind === 'service_field' && (! is_string($assertion['field'] ?? null) || ! is_array($assertion['expect'] ?? null) || $assertion['expect'] === [])) {
                throw new InvalidArgumentException('Invalid field/expect in '.$id.'.'.$kind);
            }
            if ($kind === 'events_present') {
                if (! is_array($assertion['events'] ?? null) || ! array_is_list($assertion['events']) || $assertion['events'] === []) {
                    throw new InvalidArgumentException('Invalid events in '.$id.'.'.$kind);
                }
                foreach ($assertion['events'] as $event) {
                    if (! is_array($event) || ! is_string($event['producer'] ?? null) || ! is_string($event['name'] ?? null) || ! is_int($event['version'] ?? null)) {
                        throw new InvalidArgumentException('Invalid event in '.$id.'.'.$kind);
                    }
                }
            }
        }
    }

    return $sections;
}

function requireStringList(mixed $value, string $label, bool $allowEmpty = false): void
{
    if (! is_array($value) || ! array_is_list($value)) {
        throw new InvalidArgumentException('Expected a string list: '.$label);
    }
    if ($value === [] && ! $allowEmpty) {
        throw new InvalidArgumentException('Expected a non-empty string list: '.$label);
    }
    foreach ($value as $entry) {
        if (! is_string($entry) || $entry === '') {
            throw new InvalidArgumentException('Expected non-empty strings in list: '.$label);
        }
    }
}

/** @return list<string> */
function assertAppsExact(string $root, array $expected): array
{
    $actual = array_map('basename', directories($root, 'apps/*'));

    return assertExact($actual, $expected);
}

/** @return list<string> */
function assertModulesExact(string $root, array $expected): array
{
    return assertExact(directories($root, 'modules/*/*'), $expected);
}

function assertExact(array $actual, array $expected): array
{
    sort($actual, SORT_STRING);
    sort($expected, SORT_STRING);
    if ($actual === $expected) {
        return [];
    }
    $violations = [];
    foreach (array_diff($expected, $actual) as $path) {
        $violations[] = 'Missing directory: '.$path;
    }
    foreach (array_diff($actual, $expected) as $path) {
        $violations[] = 'Unexpected directory: '.$path;
    }
    if ($violations === []) {
        $violations[] = 'Directory list differs (duplicate expected entries).';
    }

    return $violations;
}

function directories(string $root, string $pattern): array
{
    $paths = [];
    foreach (glob($root.'/'.$pattern, GLOB_ONLYDIR) ?: [] as $absolute) {
        $path = substr($absolute, strlen($root) + 1);
        if (! excludedPath($path, [])) {
            $paths[] = $path;
        }
    }

    return $paths;
}

/** @return list<string> */
function assertPathExists(string $root, array $paths): array
{
    $violations = [];
    foreach ($paths as $path) {
        if (! file_exists($root.'/'.$path)) {
            $violations[] = 'Missing path: '.$path;
        }
    }

    return $violations;
}

/** @return list<string> */
function assertPathAbsent(string $root, array $paths): array
{
    $violations = [];
    foreach ($paths as $path) {
        if (file_exists($root.'/'.$path) || is_link($root.'/'.$path)) {
            $violations[] = 'Unexpected path: '.$path;
        }
    }

    return $violations;
}

/** @return array<string, true> */
function operationIds(string $root): array
{
    $catalogs = files($root, ['contracts/*/http/v1/operations.json']);
    if ($catalogs === []) {
        throw new RuntimeException('No operation catalogs discovered.');
    }
    $ids = [];
    foreach ($catalogs as $path) {
        $catalog = readJson($root.'/'.$path);
        if (! is_array($catalog['operations'] ?? null) || ! array_is_list($catalog['operations'])) {
            throw new RuntimeException('Invalid operations catalog: '.$path);
        }
        foreach ($catalog['operations'] as $operation) {
            if (! is_array($operation) || ! is_string($operation['id'] ?? null)) {
                throw new RuntimeException('Invalid operation id in '.$path);
            }
            $ids[$operation['id']] = true;
        }
    }
    if ($ids === []) {
        throw new RuntimeException('No operations discovered in operation catalogs.');
    }

    return $ids;
}

/** @return list<string> */
function assertOpsPresent(array $ids, array $operations): array
{
    $violations = [];
    foreach ($operations as $operation) {
        if (! isset($ids[$operation])) {
            $violations[] = 'Missing operation: '.$operation;
        }
    }

    return $violations;
}

/** @return list<string> */
function assertOpsAbsent(array $ids, array $operations): array
{
    $violations = [];
    foreach ($operations as $operation) {
        if (isset($ids[$operation])) {
            $violations[] = 'Unexpected operation: '.$operation;
        }
    }

    return $violations;
}

/** @return list<string> */
function assertEventsPresent(string $root, array $events): array
{
    $violations = [];
    foreach ($events as $event) {
        $path = 'contracts/'.$event['producer'].'/events/'.$event['name'].'/v'.$event['version'].'.schema.json';
        if (! is_file($root.'/'.$path)) {
            $violations[] = 'Missing event schema: '.$path;
        }
    }

    return $violations;
}

/** @return list<string> */
function assertHandlerBound(string $root, array $operations): array
{
    $violations = [];
    foreach ($operations as $operation) {
        $owner = explode('.', $operation)[0];
        $pattern = '\\bbind\\s*\\(\\s*\''.preg_quote($operation, '~').'\'';
        if (! anyMatch($root, files($root, ['modules/'.$owner.'/*/src'], [], 'php'), '~'.$pattern.'~')) {
            $violations[] = 'No handler binding for '.$operation.' in modules/'.$owner.'/*/src';
        }
    }

    return $violations;
}

/** @return list<string> */
function assertProducerTest(string $root, array $operations): array
{
    $violations = [];
    foreach ($operations as $operation) {
        $parts = explode('.', $operation);
        if (count($parts) !== 3) {
            $violations[] = 'Expected owner.resource.verb: '.$operation;

            continue;
        }
        [$owner, $resource, $verb] = $parts;
        $path = '/internal/v1/'.str_replace('_', '-', $resource).'/'.str_replace('_', '-', $verb);
        $pattern = '~'.preg_quote($operation, '~').'|'.preg_quote($path, '~').'~';
        if (! anyMatch($root, files($root, ['modules/'.$owner.'/*/tests'], [], 'php'), $pattern)) {
            $violations[] = 'No producer test for '.$operation.' ('.$path.')';
        }
    }

    return $violations;
}

/** @return list<string> */
function assertGrep(string $root, array $assertion): array
{
    $pattern = regex($assertion['pattern']);
    $violations = [];
    $paths = [];
    foreach ($assertion['paths'] as $search) {
        $searchable = files($root, [$search], $assertion['exclude'] ?? []);
        if ($searchable === []) {
            $violations[] = 'No searchable files for '.$search;
        }
        foreach ($searchable as $path) {
            $paths[$path] = true;
        }
    }
    $paths = array_keys($paths);
    sort($paths, SORT_STRING);
    if ($assertion['kind'] === 'grep_present') {
        if (! anyMatch($root, $paths, $pattern)) {
            $violations[] = 'No match for '.$assertion['pattern'].' in '.implode(', ', $assertion['paths']);
        }

        return $violations;
    }
    foreach ($paths as $path) {
        if (matches($pattern, readText($root.'/'.$path))) {
            $violations[] = 'Forbidden match in '.$path;
        }
    }

    return $violations;
}

/** @return list<string> */
function assertServiceField(string $root, string $field, array $expected): array
{
    $violations = [];
    foreach ($expected as $id => $value) {
        $path = 'apps/'.$id.'/service.json';
        try {
            $service = readJson($root.'/'.$path);
            if (! array_key_exists($field, $service) || $service[$field] !== $value) {
                $violations[] = $path.'['.$field.']: expected '.json_encode($value).', got '.(array_key_exists($field, $service) ? json_encode($service[$field]) : '<missing>');
            }
        } catch (RuntimeException|JsonException $error) {
            $violations[] = $path.': '.$error->getMessage();
        }
    }

    return $violations;
}

/** @return list<string> */
function assertPassportHeadings(string $root, array $headings, string $glob): array
{
    $paths = files($root, [$glob]);
    if ($paths === []) {
        return ['No passport files match '.$glob];
    }
    $violations = [];
    foreach ($paths as $path) {
        $contents = readText($root.'/'.$path);
        $offset = 0;
        foreach ($headings as $heading) {
            if (preg_match('~^## '.preg_quote($heading, '~').'\\r?$~m', $contents, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $offset = $match[0][1] + strlen($match[0][0]);
            } else {
                $violations[] = $path.': missing or out-of-order heading ## '.$heading;
            }
        }
    }

    return $violations;
}

/** @return list<string> Sorted repository-relative files, with ignored directories pruned before descent. */
function files(string $root, array $paths, array $exclude = [], ?string $extension = null): array
{
    $found = [];
    foreach ($paths as $pattern) {
        foreach (glob($root.'/'.$pattern) ?: [] as $absolute) {
            $path = substr($absolute, strlen($root) + 1);
            if (excludedPath($path, $exclude)) {
                continue;
            }
            if (is_file($absolute)) {
                $found[$path] = true;

                continue;
            }
            if (! is_dir($absolute)) {
                continue;
            }
            $directory = new RecursiveDirectoryIterator($absolute, RecursiveDirectoryIterator::SKIP_DOTS);
            $filtered = new RecursiveCallbackFilterIterator($directory, function (SplFileInfo $entry) use ($root, $exclude): bool {
                return ! excludedPath(substr($entry->getPathname(), strlen($root) + 1), $exclude);
            });
            foreach (new RecursiveIteratorIterator($filtered) as $entry) {
                if ($entry->isFile()) {
                    $found[substr($entry->getPathname(), strlen($root) + 1)] = true;
                }
            }
        }
    }
    $result = array_keys($found);
    if ($extension !== null) {
        $result = array_values(array_filter($result, fn (string $path): bool => pathinfo($path, PATHINFO_EXTENSION) === $extension));
    }
    sort($result, SORT_STRING);

    return $result;
}

function excludedPath(string $path, array $exclude): bool
{
    if (preg_match('~(?:^|/)(?:vendor|storage|node_modules|\\.git|\\.private|\\.context)(?:/|$)~', $path) === 1) {
        return true;
    }
    do {
        foreach ($exclude as $pattern) {
            if (fnmatch(rtrim($pattern, '/'), $path)) {
                return true;
            }
        }
        $path = dirname($path);
    } while ($path !== '.');

    return false;
}

function regex(string $pattern): string
{
    // Choose an unused delimiter so raw PCRE backslashes stay unchanged.
    foreach (['~', '#', '%', '!', ';', '@', '`', '/', "\x01"] as $delimiter) {
        if (! str_contains($pattern, $delimiter)) {
            $regex = $delimiter.$pattern.$delimiter;
            if (@preg_match($regex, '') === false) {
                throw new InvalidArgumentException('Invalid PCRE pattern: '.$pattern.' ('.preg_last_error_msg().')');
            }

            return $regex;
        }
    }

    throw new InvalidArgumentException('No available PCRE delimiter for pattern.');
}

function matches(string $pattern, string $contents): bool
{
    $result = @preg_match($pattern, $contents);
    if ($result === false) {
        throw new RuntimeException('PCRE evaluation failed: '.preg_last_error_msg());
    }

    return $result === 1;
}

function anyMatch(string $root, array $paths, string $pattern): bool
{
    foreach ($paths as $path) {
        if (matches($pattern, readText($root.'/'.$path))) {
            return true;
        }
    }

    return false;
}

function readText(string $path): string
{
    $contents = @file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Cannot read file: '.$path);
    }

    return $contents;
}

function readJson(string $path): array
{
    try {
        $document = json_decode(readText($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new RuntimeException('Invalid JSON in '.$path.': '.$error->getMessage(), 0, $error);
    }
    if (! is_array($document)) {
        throw new RuntimeException('Expected a JSON object in '.$path);
    }

    return $document;
}
