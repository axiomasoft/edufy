<?php

declare(strict_types=1);

// D22 standalone regression: invoke the real CLI against disposable, nonempty fixtures.
// Also execute the original evaluator suite unchanged, preserving its missing-path guards.
$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
};
$invoke = static function (string $script, array $arguments = []): array {
    $command = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $script, ...$arguments]));
    exec($command.' 2>&1', $output, $exit);

    return [$exit, implode(PHP_EOL, $output)];
};
[$exit, $output] = $invoke(__DIR__.'/target-architecture-evaluator.php');
echo $output.PHP_EOL;
$expect($exit === 0 && preg_match('/target architecture evaluator: [1-9][0-9]* pass/', $output) === 1, 'original evaluator regression is nonempty and passes');

$root = dirname(__DIR__, 2);
$temporary = sys_get_temp_dir().'/edufy-retired-ids-'.bin2hex(random_bytes(8));
$put = static function (string $path, string $contents) use ($temporary): void {
    $absolute = $temporary.'/'.$path;
    if (! is_dir(dirname($absolute))) {
        mkdir(dirname($absolute), 0777, true);
    }
    if (file_put_contents($absolute, $contents) === false) {
        throw new RuntimeException('Cannot write fixture: '.$path);
    }
};
$json = static function (string $path, mixed $document) use ($put): void {
    $put($path, json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
};
$canonical = json_decode(file_get_contents(__DIR__.'/target-architecture.json'), true, 512, JSON_THROW_ON_ERROR);
$section = $canonical['sections']['cells'];
$grep = array_values(array_filter($section['assert'], static fn (array $a): bool => $a['kind'] === 'grep_absent'))[0];
$pins = $section['compatibility_pins'];
$fixtureFiles = ['tools/tests/target-architecture.php'];
foreach ($pins as $pin) {
    array_push($fixtureFiles, $pin['path'], $pin['canonical_path'], ...array_column($pin['references'], 'path'));
}
$original = [];
foreach (array_unique($fixtureFiles) as $path) {
    $contents = file_get_contents($root.'/'.$path);
    if ($contents === false) {
        throw new RuntimeException('Cannot read fixture source: '.$path);
    }
    $original[$path] = $contents;
}
$restore = static function () use ($original, $put): void {
    foreach ($original as $path => $contents) {
        $put($path, $contents);
    }
};
$run = static function (string $name, int $want = 0, ?string $diagnostic = null, ?array $candidatePins = null, ?array $assertion = null) use ($pins, $grep, $json, $invoke, $temporary, $expect): void {
    $json('tools/tests/target-architecture.json', ['version' => 1, 'sections' => ['regression' => [
        'item' => 'P3.2/U9', 'assert' => [$assertion ?? $grep], 'compatibility_pins' => $candidatePins ?? $pins,
    ]]]);
    [$exit, $output] = $invoke($temporary.'/tools/tests/target-architecture.php', ['--json']);
    $expect($exit === $want, $name.' exits '.$want.'; got '.$exit.': '.$output);
    if ($want !== 64) {
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['sections']['regression'];
        $expect($result['pass'] === ($want === 0) && ($result['violations'] === []) === ($want === 0), $name.' real interpreter verdict');
    }
    if ($diagnostic !== null) {
        $expect(str_contains($output, $diagnostic), $name.' includes '.$diagnostic.': '.$output);
    }
    echo 'PASS '.$name.PHP_EOL;
};
$mutate = static function (string $path, callable $change) use ($original, $json): void {
    $document = json_decode($original[$path], true, 512, JSON_THROW_ON_ERROR);
    $change($document);
    $json($path, $document);
};
$retired = 'aca'.'demy';
$other = 'learn'.'ing';

try {
    $restore();
    foreach ($grep['paths'] as $path) {
        $put($path === 'compose.yaml' ? $path : $path.'/clean.txt', 'clean');
    }
    $run('all fourteen exact published pins pass in a nonempty original scan');
    foreach ($original as $path => $contents) {
        if (str_ends_with($path, '.json')) {
            $json($path, json_decode($contents, false, 512, JSON_THROW_ON_ERROR));
        }
    }
    $run('formatting changes preserve canonical digests and exact token spans');
    $restore();

    // Every individual pin is mandatory, typed, in scope and bound to immutable provenance.
    foreach ($pins as $index => $pin) {
        $candidate = $pins;
        array_splice($candidate, $index, 1);
        $run('missing pin '.$index, 64, 'Missing closed compatibility pins', $candidate);
        unlink($temporary.'/'.$pin['path']);
        $run('missing pinned file '.$index, 1, 'Stale pin outside searchable files');
        $restore();
        $candidate = $pins;
        $candidate[$index]['sha256'] = str_repeat('0', 64);
        $run('digest mismatch '.$index, 1, 'Compatibility digest mismatch', $candidate);
    }
    $run('empty pin list', 64, 'non-empty list', []);
    $run('duplicate pin', 64, 'Duplicate compatibility pin', [...$pins, $pins[0]]);
    foreach (['pointer' => '/examples/1/scope/owner', 'value' => 1, 'category' => 'generated', 'baseline_revision' => 'HEAD', 'baseline_path' => 'missing.json', 'canonical_path' => 'unproven.json', 'reason' => '', 'sha256' => 'short'] as $field => $value) {
        $candidate = $pins;
        $candidate[0][$field] = $value;
        $run('invalid pin schema '.$field, 64, null, $candidate);
    }
    $candidate = $pins;
    $candidate[0]['file_exemption'] = true;
    $run('generic exemption fields are rejected', 64, 'Invalid compatibility pin fields', $candidate);
    $candidate = $pins;
    $candidate[0]['references'][] = $candidate[0]['references'][0];
    $run('duplicate reference pin', 64, 'Invalid/duplicate compatibility reference', $candidate);
    $candidate = $pins;
    $candidate[0]['references'] = [];
    $run('missing transitive reference pins', 1, 'Referenced schema digest/set mismatch', $candidate);
    $assertion = $grep;
    $assertion['paths'] = ['packages'];
    $run('pins outside search scope are stale', 1, 'Stale pin outside searchable files', null, $assertion);
    $assertion = $grep;
    $assertion['exclude'][] = $pins[0]['path'];
    $run('a file exclusion cannot bypass a mandatory pin', 1, 'Stale pin outside searchable files', null, $assertion);
    $assertion = $grep;
    $assertion['pattern'] = 'absent-token';
    $run('a pin without an exact matching token is stale', 1, 'Stale pin without an exact forbidden token span', null, $assertion);
    $assertion = $grep;
    $assertion['kind'] = 'grep_present';
    $run('pins cannot attach to a different assertion kind', 64, 'require exactly one grep_absent', null, $assertion);

    // These remain live errors even with healthy compatibility pins alongside them.
    $live = [
        'contracts/files/http/v1/operations.json' => ['operations' => [['consumer_service' => $retired]]],
        'apps/files/service.json' => ['outgoing_owners' => [$retired]],
        'apps/files/roles.json' => ['roles' => [$retired]],
        'apps/files/routes.json' => ['routes' => [$retired]],
        'apps/platform/lifecycle.json' => ['required_ack_owners' => [$retired]],
        'modules/files/Files/tests/Double.json' => ['owner' => $retired],
        'contracts/files/events/asyncapi.generated.json' => ['x-edufy-consumers' => [$retired]],
        'modules/files/Files/resources/events-active.json' => ['producer' => $retired],
    ];
    foreach ($live as $path => $document) {
        $json($path, $document);
        $run('live reference '.$path, 1, 'Forbidden match in '.$path);
        $candidate = $pins;
        $candidate[0]['path'] = $path;
        $candidate[0]['pointer'] = '/owner';
        $run('forged pin on active metadata '.$path, 64, 'Not a closed compatibility location', $candidate);
        unlink($temporary.'/'.$path);
    }
    foreach (['modules/platform/Platform/src/LifecycleOwners.php', 'modules/content/ContentStudio/src/Owner.php', 'modules/files/Files/tests/Double.php', 'apps/files/config/owners.php', 'apps/files/routes.php', 'tools/bin/consumer.php'] as $path) {
        $put($path, '<?php const PINNED = [\''.$retired.'\'];');
        $run('PHP runtime/config/test reference '.$path, 1, 'Forbidden match in '.$path);
        $candidate = $pins;
        $candidate[0]['path'] = $path;
        $run('PHP is never an eligible pin '.$path, 64, 'Not a closed compatibility location', $candidate);
        unlink($temporary.'/'.$path);
    }
    $candidate = $pins;
    $candidate[0]['pointer'] = '/properties/producer/const';
    $run('an event producer is never an eligible pin', 64, 'Not a closed compatibility location', $candidate);

    $event = $pins[0]['path'];
    $mutate($event, static function (array &$d): void {
        unset($d['examples'][0]['scope']['owner']);
    });
    $run('a missing JSON scalar pointer fails closed', 1, 'Missing/changed typed scalar pointer');
    $restore();
    foreach (['schema location', 'schema producer', 'example producer', 'scope pointer', 'typed scope', 'payload', 'schema dialect', 'object type'] as $case) {
        $mutate($event, static function (array &$d) use ($case, $retired): void {
            match ($case) {
                'schema location' => $d['$id'] = 'https://contracts.edufy.internal/content/events/changed/v1.schema.json',
                'schema producer' => $d['properties']['producer']['const'] = 'content',
                'example producer' => $d['examples'][0]['producer'] = $retired,
                'scope pointer' => $d['examples'][0]['scope']['owner'] = null,
                'typed scope' => $d['examples'][0]['scope']['owner'] = ['value' => $retired],
                'payload' => $d['properties']['payload']['additionalProperties'] = true,
                'schema dialect' => $d['$schema'] = 'https://json-schema.org/draft/2019-09/schema',
                'object type' => $d['properties']['extra'] = (object) [],
            };
        });
        $run('moved event rejects changed '.$case, 1, 'Compatibility pin');
        $restore();
    }
    foreach (['contracts/_shared/event.schema.json', 'contracts/_shared/command.schema.json', 'contracts/_shared/scope.schema.json'] as $path) {
        $mutate($path, static function (array &$d): void {
            $d['description'] = 'changed dependency';
        });
        $run('transitive dependency drift '.$path, 1, 'Referenced schema digest/set mismatch');
        $restore();
        unlink($temporary.'/'.$path);
        $run('missing transitive dependency '.$path, 1, 'Cannot read file:');
        $restore();
    }
    foreach ([$pins[5]['path'], $pins[6]['path'], $pins[7]['path']] as $path) {
        $mutate($path, static function (array &$d): void {
            $d['title'] .= ' changed';
        });
        $run('published schema surrounding content is immutable '.$path, 1, 'Compatibility digest mismatch');
        $restore();
    }
    $registry = $pins[9]['path'];
    foreach (['name', 'type', 'required', 'values'] as $field) {
        $mutate($registry, static function (array &$d) use ($field): void {
            $value = &$d['events'][0]['payload_fields'][3];
            $value[$field] = match ($field) {
                'name' => 'active_owner', 'type' => 'string', 'required' => false,
                'values' => [$value['values'][0], ...array_reverse(array_slice($value['values'], 1))],
            };
        });
        $run('registry projection rejects changed '.$field, 1, 'Registry is not the exact published enum projection');
        $restore();
    }
    $mutate($registry, static function (array &$d): void {
        $d['events'][0]['emitters'][] = 'Extra';
    });
    $run('registry surrounding active metadata is pinned too', 1, 'Compatibility digest mismatch');
    $restore();

    // Same-line/key/escaped-pointer probes. Re-pin the adversarial fixture digest deliberately:
    // this proves span discrimination independently of the surrounding-schema digest failure.
    // Production pins are never recomputed by the interpreter.
    $lifecycle = $pins[6]['path'];
    foreach (['second' => $retired, 'a/b~c' => $other, $retired => 'ordinary'] as $key => $value) {
        $document = json_decode($original[$lifecycle], true, 512, JSON_THROW_ON_ERROR);
        $document[$key] = $value;
        $sort = static function (mixed $node) use (&$sort): mixed {
            if (is_array($node)) {
                if (! array_is_list($node)) {
                    ksort($node, SORT_STRING);
                }

                return array_map($sort, $node);
            }

            return $node;
        };
        $json($lifecycle, $document);
        $candidate = $pins;
        $candidate[6]['sha256'] = $candidate[6]['schema_sha256'] = hash('sha256', json_encode($sort($document), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $run('same-file second token survives exact span suppression '.$key, 1, 'Forbidden match in '.$lifecycle, $candidate);
        $restore();
    }
    $put($event, str_replace('"owner": "'.$retired.'"', '"owner": "'.$retired.'", "owner": "'.$retired.'"', $original[$event]));
    $run('duplicate JSON keys cannot alias a pinned pointer', 1, 'Duplicate JSON object key');
    $restore();
    $put($event, '{ invalid JSON');
    $run('invalid pinned JSON fails closed', 1, 'Compatibility pin');
    $restore();
    $put($event, str_replace('"owner": "'.$retired.'"', '"owner": "aca\\u0064emy"', $original[$event]));
    $run('semantically identical escaped token without original match is stale', 1, 'Stale pin without an exact forbidden token span');
    $restore();
    $run('healthy exact pins still pass after all mutations are removed');
} finally {
    if (is_dir($temporary)) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($temporary);
    }
}

echo 'retired IDs: '.$passed.' assertions passed; original evaluator suite retained'.PHP_EOL;
