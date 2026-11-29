<?php

declare(strict_types=1);

use function EdufyTools\astFactsFingerprints;

require_once dirname(__DIR__).'/bin/lib/ast-facts.php';

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function put(string $root, string $path, string $bytes): void
{
    $file = $root.'/'.$path;
    if (! is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    check(file_put_contents($file, $bytes) !== false, 'cannot write fixture: '.$path);
}

function document(string $root, string $path, array $data): void
{
    put($root, $path, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}

function run(string $root, array $command, string $input = ''): string
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root);
    check(is_resource($process), 'cannot run '.implode(' ', $command));
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process) === 0, implode(' ', $command)." failed\n".$output);

    return $output;
}

function git(string $root, string ...$arguments): string
{
    return trim(run($root, ['git', '-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false', ...$arguments]));
}

function commit(string $root): string
{
    git($root, 'add', '-A');
    git($root, 'commit', '--quiet', '-m', 'impact fixture');

    return git($root, 'rev-parse', 'HEAD');
}

function select(string $root, array $arguments, string $paths = ''): array
{
    $output = run($root, [PHP_BINARY, 'tools/bin/impact', ...$arguments], $paths);
    // The CLI prints the human-readable status on stderr after the JSON.
    $result = json_decode(explode("\nimpact: ", $output, 2)[0], true, flags: JSON_THROW_ON_ERROR);
    foreach ($result['shadow'] ?? [] as $key => $value) {
        if (in_array($key, ['full', 'services', 'modules', 'narrowed_operations', 'fallbacks'], true)) {
            check($result[$key] === $value, 'shadow differs for '.$key.': '.$output);
        }
    }

    return $result;
}

function assertSelection(array $result, array $modules, array $narrowed, array $fallbacks): void
{
    check(! $result['full'] && $result['modules'] === $modules && $result['narrowed_operations'] === $narrowed
        && $result['fallbacks'] === $fallbacks, 'unexpected impact: '.json_encode($result));
}

function callEdge(string $to, string $file): array
{
    return ['from' => 'Fixture::run', 'to' => $to, 'file' => $file, 'line' => 2, 'kind' => 'method', 'commit_boundary' => false];
}

$source = dirname(__DIR__, 2);
$root = sys_get_temp_dir().'/edufy-impact-operation-'.bin2hex(random_bytes(8));
check(mkdir($root), 'cannot create fixture');
try {
    foreach (['impact', 'lib/workspace.php', 'lib/impact-shadow.php', 'lib/ast-facts.php'] as $file) {
        put($root, 'tools/bin/'.$file, file_get_contents($source.'/tools/bin/'.$file));
    }
    $serviceModules = [
        'admin' => [], 'ai' => ['AiCore'], 'commerce' => [], 'community' => [], 'content' => [], 'files' => [],
        'government' => [], 'identity' => [], 'messaging' => [], 'moderation' => [], 'platform' => [],
        'school' => ['SchoolOrg', 'Contingent', 'Timetable', 'Clubs', 'Journal'], 'student' => [], 'support' => [],
    ];
    $op = 'ai.runs.decide';
    $other = 'ai.runs.read';
    $catalogPath = 'contracts/ai/http/v1/operations.json';
    $schemaDir = 'contracts/ai/http/v1/schemas/';
    $direct = $schemaDir.'decide.request.json';
    $leaf = $schemaDir.'fragments/runs/decide.json';
    $shared = 'contracts/_shared/error.schema.json';
    $graphs = [];
    put($root, 'tools/composer.lock', '{}');
    put($root, 'tools/phpstan/ast-facts.neon', '');
    foreach ($serviceModules as $id => $modules) {
        $kind = in_array($id, ['admin', 'student'], true) ? 'bff' : 'owner';
        document($root, "apps/{$id}/service.json", [
            'id' => $id, 'kind' => $kind, 'modules' => $modules,
            'provides' => ['http' => $id === 'ai' ? [$op, $other] : [], 'events' => []],
            'consumes' => ['http' => $id === 'school' ? [$op, $other] : [], 'events' => []],
        ]);
        put($root, "apps/{$id}/composer.lock", '{}');
        put($root, "apps/{$id}/composer.json", '{}');
        foreach ($modules as $module) {
            document($root, "modules/{$id}/{$module}/composer.json", [
                'name' => 'edufy/'.strtolower($module), 'extra' => ['edufy' => ['depends_on' => []]],
            ]);
            put($root, "modules/{$id}/{$module}/src/Wire.php", "<?php\n");
        }
        if (in_array($id, ['ai', 'school'], true)) {
            $graphs[$id] = [
                'schema_version' => 'edufy.ast-facts.v1', 'service' => $id, 'modules' => $modules,
                'fingerprints' => astFactsFingerprints($root, $id), 'coverage' => ['status' => 'complete', 'gaps' => []],
                'wire_handlers' => [], 'call_edges' => [], 'container_bindings' => [],
            ];
        }
    }
    $ownerFile = 'modules/ai/AiCore/src/Wire.php';
    $graphs['ai']['wire_handlers'] = [
        ['operation_id' => $op, 'file' => $ownerFile, 'resolution' => 'resolved'],
        ['operation_id' => $other, 'file' => $ownerFile, 'resolution' => 'resolved'],
    ];
    $journal = 'modules/school/Journal/src/Wire.php';
    $clubs = 'modules/school/Clubs/src/Wire.php';
    put($root, $clubs, "<?php\n\$client->call('ai.runs.read', [], \$context);\n");
    $graphs['school']['fingerprints'] = astFactsFingerprints($root, 'school');
    $graphs['school']['call_edges'] = [callEdge('Edufy\\Wire\\Client\\WireClient::call', $clubs)];
    $paths = [];
    foreach ($graphs as $id => $graph) {
        $paths[$id] = "architecture/generated/ast-facts/{$id}.json";
        document($root, $paths[$id], $graph);
    }
    $catalog = ['owner' => 'ai', 'version' => 1, 'operations' => [
        ['id' => $op, 'request_schema' => 'schemas/decide.request.json',
            'ports' => [['consumer_service' => 'school', 'consumer_module' => 'Journal']]],
        ['id' => $other, 'request' => 'read.request.schema.json'],
    ]];
    document($root, $catalogPath, $catalog);
    document($root, $direct, ['$ref' => 'fragments/runs/decide.json#/$defs/body']);
    document($root, $leaf, ['$defs' => ['body' => ['type' => 'object']]]);
    $flat = 'contracts/ai/http/v1/read.request.schema.json';
    document($root, $flat, ['type' => 'object']);
    document($root, $shared, ['type' => 'object']);
    git($root, 'init', '--quiet', '--template=');
    git($root, 'config', 'user.name', 'Impact fixture');
    git($root, 'config', 'user.email', 'impact@example.invalid');
    $base = commit($root);

    $changed = $catalog;
    $changed['operations'][0]['description'] = 'changed operation';
    document($root, $catalogPath, $changed);
    $head = commit($root);
    $expected = [['operation_id' => $op, 'owner' => 'ai:AiCore', 'consumers' => ['school:Journal'], 'graph_status' => 'complete']];
    $narrow = ['ai:AiCore', 'school:Journal'];
    $broad = ['ai:AiCore', 'school:Clubs', 'school:Contingent', 'school:Journal', 'school:SchoolOrg', 'school:Timetable'];
    $github = $root.'/github-output';
    $result = select($root, [$base, $head, '--shadow', '--github-output='.$github]);
    assertSelection($result, $narrow, $expected, []);
    check($result['services'] === ['ai', 'school'] && $result['image_services'] === ['ai', 'identity', 'school'], 'release images');
    check(file_get_contents($github) === "services=[\"ai\",\"school\"]\nimage_services=[\"ai\",\"identity\",\"school\"]\n"
        ."modules=[\"ai:AiCore\",\"school:Journal\"]\nfull=false\nany=true\nphp_files=[]\n", 'GitHub output');
    unlink($github);
    echo "PASS per-operation selection, shadow, image and GitHub outputs\n";

    foreach ([$direct, $leaf, $flat] as $path) {
        git($root, 'reset', '--hard', $base);
        $schema = json_decode(file_get_contents($root.'/'.$path), true, flags: JSON_THROW_ON_ERROR);
        $schema['description'] = 'changed schema';
        document($root, $path, $schema);
        $result = select($root, [$base, commit($root), '--shadow']);
        if ($path === $flat) {
            assertSelection($result, ['ai:AiCore', 'school:Clubs'], [
                ['operation_id' => $other, 'owner' => 'ai:AiCore', 'consumers' => ['school:Clubs'], 'graph_status' => 'complete'],
            ], []);
        } else {
            assertSelection($result, $narrow, $expected, []);
        }
    }
    echo "PASS direct, transitive and flat-layout schema attribution, including AST-only consumer\n";

    git($root, 'reset', '--hard', $head);
    put($root, $catalogPath, '{dirty invalid');
    put($root, $paths['ai'], '{dirty invalid');
    assertSelection(select($root, [$base, $head, '--shadow']), $narrow, $expected, []);
    commit($root);
    assertSelection(select($root, [$base, $head, '--shadow']), $narrow, $expected, []);
    assertSelection(select($root, [$base, '--files=-'], $catalogPath."\n"), $broad, [], ['contract-fallback-unparseable-or-added:ai']);
    git($root, 'reset', '--hard', $head);
    assertSelection(select($root, [$base, '--files=-'], $catalogPath."\n"), $narrow, $expected, []);
    assertSelection(select($root, ['--files=-', '--shadow'], $catalogPath."\n"), $broad, [], ['contract-fallback-no-base-diff:ai']);
    put($root, $ownerFile, "<?php // different checkout input\n");
    assertSelection(select($root, [$base, $head]), $broad, [], ['contract-fallback-incomplete-graph:ai:snapshot-mismatch']);
    echo "PASS immutable head, live worktree, fingerprint input parity and missing-baseline modes\n";

    foreach (['stale', 'partial-or-gaps', 'gaps', 'missing-or-unparseable', 'unmapped-handler'] as $case) {
        git($root, 'reset', '--hard', $head);
        $graph = $graphs['ai'];
        if ($case === 'missing-or-unparseable') {
            unlink($root.'/'.$paths['ai']);
        } else {
            match ($case) {
                'stale' => $graph['fingerprints']['sources_sha256'] = str_repeat('0', 64),
                'partial-or-gaps' => $graph['coverage']['status'] = 'partial',
                'gaps' => $graph['coverage']['gaps'][] = ['reason' => 'unresolved'],
                'unmapped-handler' => array_shift($graph['wire_handlers']),
            };
            document($root, $paths['ai'], $graph);
        }
        $result = select($root, [$base, '--files=-'], $catalogPath."\n");
        $reason = $case === 'unmapped-handler' ? "contract-fallback-unmapped-handler:{$op}"
            : 'contract-fallback-incomplete-graph:ai:'.($case === 'gaps' ? 'partial-or-gaps' : $case);
        assertSelection($result, $case === 'unmapped-handler' ? $narrow : $broad, [], [$reason]);
    }
    git($root, 'reset', '--hard', $head);
    unlink($root.'/'.$paths['school']);
    assertSelection(select($root, [$base, '--files=-'], $catalogPath."\n"), $broad, [],
        ['contract-fallback-incomplete-graph:school:missing-or-unparseable']);
    echo "PASS missing, stale, partial and gapped facts and missing handler fallbacks\n";

    git($root, 'reset', '--hard', $base);
    put($root, $clubs, "<?php\n\$client->Call('ai.runs.decide', [], \$context);\n");
    $graph = $graphs['school'];
    $graph['fingerprints'] = astFactsFingerprints($root, 'school');
    $edge = callEdge('Edufy\\Wire\\Client\\WireClient::Call', $clubs);
    $graph['call_edges'] = [$edge];
    document($root, $paths['school'], $graph);
    $mixedCaseBase = commit($root);
    document($root, $catalogPath, $changed);
    $mixedCaseHead = commit($root);
    $both = $expected;
    $both[0]['consumers'] = ['school:Clubs', 'school:Journal'];
    assertSelection(select($root, [$mixedCaseBase, $mixedCaseHead, '--shadow']),
        ['ai:AiCore', 'school:Clubs', 'school:Journal'], $both, []);
    foreach ([[], $other, (object) ['id' => $other], [$other, null], ['invalid id']] as $invalidIds) {
        $graph['call_edges'] = [$edge + ['operation_ids' => $invalidIds]];
        document($root, $paths['school'], $graph);
        assertSelection(select($root, [$mixedCaseBase, '--files=-'], $catalogPath."\n"),
            ['ai:AiCore', 'school:Clubs', 'school:Journal'], $both, []);
    }
    foreach (['to', 'from', 'file', 'line', 'kind', 'commit_boundary'] as $field) {
        $graph['call_edges'] = [array_diff_key($edge, [$field => true])];
        document($root, $paths['school'], $graph);
        assertSelection(select($root, [$mixedCaseBase, '--files=-'], $catalogPath."\n"), $broad, [],
            ['contract-fallback-incomplete-graph:school:invalid-call-edge']);
    }
    echo "PASS mixed-case WireClient method and malformed call-edge fallbacks\n";

    // The collector can omit the edge altogether for a nullsafe method call.
    git($root, 'reset', '--hard', $mixedCaseBase);
    put($root, $clubs, "<?php\n\$client?-> /* optional client */ CaLl(\$operationId, [], \$context);\n");
    $graph['call_edges'] = [];
    $graph['fingerprints'] = astFactsFingerprints($root, 'school');
    document($root, $paths['school'], $graph);
    $nullsafeBase = commit($root);
    document($root, $catalogPath, $changed);
    assertSelection(select($root, [$nullsafeBase, commit($root), '--shadow']), $broad, [],
        ['contract-fallback-incomplete-graph:school:unresolved-wire-call']);

    git($root, 'reset', '--hard', $head);
    $graph = $graphs['school'];
    $graph['wire_calls'] = [['operation_id' => $op, 'file' => $clubs]];
    $graph['container_bindings'] = [['operation' => $op, 'file' => $journal]];
    document($root, $paths['school'], $graph);
    assertSelection(select($root, [$base, '--files=-'], $catalogPath."\n"), ['ai:AiCore', 'school:Clubs', 'school:Journal'], $both, []);
    // A missing candidate port still has to run its baseline module.
    document($root, $paths['school'], $graphs['school']);
    $removed = $catalog;
    unset($removed['operations'][0]['ports']);
    document($root, $catalogPath, $removed);
    assertSelection(select($root, [$base, '--files=-'], $catalogPath."\n"), $narrow, $expected, []);
    git($root, 'reset', '--hard', $head);
    $studentManifest = 'apps/student/service.json';
    $student = json_decode(file_get_contents($root.'/'.$studentManifest), true, flags: JSON_THROW_ON_ERROR);
    $student['consumes']['http'][] = $op;
    document($root, $studentManifest, $student);
    $studentFile = 'apps/student/app/Adapter.php';
    put($root, $studentFile, "<?php\n");
    document($root, 'architecture/generated/ast-facts/student.json', [
        'schema_version' => 'edufy.ast-facts.v1', 'service' => 'student', 'modules' => [],
        'fingerprints' => astFactsFingerprints($root, 'student'), 'coverage' => ['status' => 'complete', 'gaps' => []],
        'wire_handlers' => [], 'call_edges' => [callEdge($op, $studentFile)], 'container_bindings' => [],
    ]);
    $result = select($root, [$base, '--files=-'], $catalogPath."\n");
    assertSelection($result, $narrow, $expected, []);
    check($result['services'] === ['ai', 'school', 'student'], 'BFF consumer not selected');
    echo "PASS union of baseline ports, wire calls, container bindings and BFF consumers\n";

    git($root, 'reset', '--hard', $base);
    git($root, 'clean', '-fd');
    $top = $catalog;
    $top['version']++;
    document($root, $catalogPath, $top);
    assertSelection(select($root, [$base, commit($root), '--shadow']), $broad, [], ['contract-fallback-toplevel-changed:ai']);
    foreach (['add', 'delete'] as $case) {
        git($root, 'reset', '--hard', $base);
        unlink($root.'/'.$catalogPath);
        $missing = commit($root);
        $refs = $case === 'delete' ? [$base, $missing] : [$missing, $base];
        assertSelection(select($root, $refs), $broad, [], ['contract-fallback-unparseable-or-added:ai']);
    }
    git($root, 'reset', '--hard', $base);
    $formatted = ['operations' => array_reverse($catalog['operations']), 'version' => 1, 'owner' => 'ai'];
    document($root, $catalogPath, $formatted);
    assertSelection(select($root, [$base, commit($root), '--shadow']), ['ai:AiCore'], [], []);
    echo "PASS catalog formatting, top-level edits, addition and deletion\n";

    git($root, 'reset', '--hard', $base);
    foreach (['../../../_shared/error.schema.json', 'nonexistent.json', '#/bad'] as $reference) {
        document($root, $flat, ['$ref' => $reference]);
        assertSelection(select($root, [$base, '--files=-'], $flat."\n"), $broad, [],
            ['contract-fallback-shared-or-unmapped-schema:'.$flat]);
    }
    git($root, 'reset', '--hard', $base);
    $unmapped = $schemaDir.'unused.json';
    document($root, $unmapped, ['type' => 'object']);
    assertSelection(select($root, [$base, '--files=-'], $unmapped."\n"), $broad, [],
        ['contract-fallback-shared-or-unmapped-schema:'.$unmapped]);
    unlink($root.'/'.$unmapped);
    $external = 'contracts/ai/events/published/v1.schema.json';
    document($root, $external, ['$ref' => '../../http/v1/schemas/decide.request.json']);
    $externalBase = commit($root);
    document($root, $leaf, ['$defs' => ['body' => ['type' => 'string']]]);
    assertSelection(select($root, [$externalBase, commit($root)]), $broad, [],
        ['contract-fallback-shared-or-unmapped-schema:'.$leaf]);
    git($root, 'reset', '--hard', $base);
    $external = 'contracts/files/http/v1/schemas/upload.request.json';
    $relative = '../../../../ai/http/v1/schemas/fragments/runs/decide.json';
    document($root, $external, ['$ref' => $relative]);
    $crossOwnerBase = commit($root);
    document($root, $leaf, ['$defs' => ['body' => ['type' => 'string']]]);
    $assertCrossOwner = static function (array $result) use ($leaf, $serviceModules): void {
        check($result['full'] && $result['services'] === array_keys($serviceModules) && $result['narrowed_operations'] === [],
            'cross-owner schema dependency did not trigger full selection: '.json_encode($result));
        check($result['fallbacks'] === ['contract-fallback-cross-owner-schema:'.$leaf], 'cross-owner schema diagnostics');
    };
    $assertCrossOwner(select($root, [$crossOwnerBase, commit($root), '--shadow']));
    unlink($root.'/'.$external);
    $assertCrossOwner(select($root, [$crossOwnerBase, '--files=-'], $leaf."\n"));
    document($root, $external, ['$ref' => 'https://contracts.edufy.internal/ai/http/v1/schemas/decide.request.json']);
    $assertCrossOwner(select($root, [$base, '--files=-'], $leaf."\n"));
    $assertCrossOwner(select($root, ['--files=-'], $leaf."\n"));
    echo "PASS cross-owner schema fallback for baseline and candidate references\n";
    foreach ([$shared, 'packages/wire/Example.php', 'tools/bin/impact', 'docker/compose.yml', '.github/workflows/tests.yml',
        'architecture/generated/dependencies.json', 'composer.json'] as $path) {
        $result = select($root, ['--files=-'], $path."\n");
        check($result['full'] && count($result['services']) === 14 && $result['narrowed_operations'] === [], 'global path narrowed: '.$path);
        check($result['fallbacks'] === ($path === $shared ? ['contract-fallback-shared-path:'.$shared] : []), 'global path diagnostics');
    }
    assertSelection(select($root, ['--files=-'], "apps/school/artisan\n"), array_values(array_diff($broad, ['ai:AiCore'])), [], []);
    echo "PASS schema and global fallbacks, and whole-service app selection\n";
} finally {
    run(sys_get_temp_dir(), ['rm', '-rf', '--', $root]);
}
