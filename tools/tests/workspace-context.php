<?php

declare(strict_types=1);

// Focused generator and context-pack regression tests: disposable files, no database or workspace gates.
require __DIR__.'/../bin/lib/workspace.php';

use function EdufyTools\contextArtifacts;
use function EdufyTools\contextJson;
use function EdufyTools\readJson;
use function EdufyTools\root;
use function EdufyTools\writeContextFile;

$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$temporary = sys_get_temp_dir().'/edufy-workspace-context-'.bin2hex(random_bytes(6));
$put = static function (string $path, string $contents) use ($temporary): void {
    writeContextFile($temporary.'/'.$path, $contents);
};
$json = static function (string $path, mixed $value) use ($put): void {
    $put($path, contextJson($value));
};
$run = static function (array $arguments, int $want = 0) use ($temporary, $expect): string {
    $command = escapeshellarg(PHP_BINARY).' '.implode(' ', array_map('escapeshellarg', [$temporary.'/tools/bin/'.array_shift($arguments), ...$arguments]));
    exec($command.' 2>&1', $output, $exit);
    $text = implode(PHP_EOL, $output);
    $expect($exit === $want, implode(' ', $arguments).' exits '.$want.': '.$text);

    return $text;
};

try {
    foreach (['tools/bin/lib/workspace.php', 'tools/bin/lib/context-view.php', 'tools/bin/lib/ast-facts.php',
        'tools/bin/workspace', 'tools/bin/context-pack'] as $path) {
        $put($path, (string) file_get_contents(root().'/'.$path));
    }
    $services = [];
    foreach (['school' => ['Journal', 'SchoolOrg'], 'identity' => ['Identity']] as $id => $names) {
        $services[$id] = ['id' => $id, 'modules' => $names, 'kind' => 'owner', 'processes' => (object) ['http' => new stdClass],
            'provides' => ['http' => [], 'events' => []], 'consumes' => ['http' => [], 'events' => []]];
    }
    $services['school']['provides'] = ['http' => ['school.visibility.check'], 'events' => ['journal.mark.published', 'contingent.transfer.completed']];
    $services['identity']['provides']['http'] = ['identity.account_reader.exists'];
    $services['school']['consumes']['http'] = ['identity.account_reader.exists'];
    $services['identity']['consumes']['events'] = ['journal.mark.published'];
    foreach ($services as $id => $service) {
        $json('apps/'.$id.'/service.json', $service);
    }
    $modules = [];
    $records = [];
    $passport = static function (string $name): string {
        $section = static function (string $title): string {
            return "## {$title}\n\n—\n\nнет данных на 2026-10-28\n";
        };
        $text = '# '.$name."\n\n";
        foreach (['Purpose', 'Ubiquitous language', 'Owner', 'Aggregates', 'Invariants', 'Owned data'] as $title) {
            $text .= $section($title)."\n";
        }
        $text .= "<!-- generated:contracts -->\n";
        foreach (['Public commands', 'Public queries', 'Published events', 'Consumed contracts'] as $title) {
            $text .= $section($title)."\n";
        }
        $text .= "<!-- /generated:contracts -->\n\n";
        foreach (['Authorization', 'Failure modes', 'Entry points', 'Tests', 'ADRs', 'Non-goals', 'Open risks'] as $title) {
            $text .= $section($title)."\n";
        }

        return rtrim($text)."\n";
    };
    foreach (['Journal' => 'school', 'SchoolOrg' => 'school', 'Identity' => 'identity'] as $name => $service) {
        $source = readJson(root().'/modules/'.$service.'/'.$name.'/composer.json');
        $directory = 'modules/'.$service.'/'.$name;
        $source['require'] = $name === 'Journal' ? ['edufy/school-org' => 'dev-main', 'edufy/kernel' => 'dev-main', 'edufy/identity' => 'dev-main'] : [];
        $source['require-dev'] = ['edufy/journal' => 'dev-main'];
        $json($directory.'/composer.json', $source);
        $put($directory.'/CONTEXT.md', $passport($name));
        $modules[$name] = ['name' => $source['name'], 'service' => $service, 'dir' => $directory, 'composer' => $source];
        $records[] = ['name' => $name, 'service' => $service, 'namespace' => $name.'\\', 'path' => $directory.'/src/',
            'module_short' => strtolower($name), 'provider' => ['class' => $name.'\\'.$name.'ServiceProvider', 'path' => $directory.'/src/'.$name.'ServiceProvider.php'],
            'owns_tables' => $name === 'Journal' ? ['lsn_assignments'] : [], 'passport' => $directory.'/CONTEXT.md'];
    }
    $put('modules/school/Journal/src/JournalServiceProvider.php', <<<'PHP'
<?php
// $handlers->bind('school.participants.read', $ignored);
$text = '$handlers->bind("school.participants.read", $ignored)';
$handlers->bind('school.visibility.check', $handler);
$handlers->bind("school.visibility.check", $handler);
$app->bind('unrelated', $handler);
PHP);
    foreach (['tests/Unit/Nested/Example.php', 'tests/Feature/Example.php', 'tests/Integration/Example.php',
        'routes/console.php', 'src/Presentation/Console/ExampleCommand.php', 'src/Presentation/Internal/ExampleHandler.php',
        'database/migrations/2026_09_13_040102_create_lsn_assignments_table.php'] as $path) {
        $put('modules/school/Journal/'.$path, '<?php');
    }
    $ports = [
        ['consumer_service' => 'school', 'consumer_module' => 'Journal', 'port' => 'Journal\\Application\\Ports\\Identity\\AccountReader', 'method' => 'exists'],
        ['consumer_service' => 'school', 'consumer_module' => 'SchoolOrg', 'port' => 'SchoolOrg\\Application\\Ports\\Identity\\AccountReader', 'method' => 'exists'],
    ];
    foreach (['identity' => ['identity.account_reader.exists', [...$ports, $ports[0]]], 'school' => ['school.visibility.check', []]] as $owner => [$id, $consumers]) {
        $operation = ['id' => $id, 'kind' => 'query', 'request' => 'request.schema.json', 'responses' => ['200' => 'response.schema.json', 'error' => '../../../_shared/error.schema.json'], 'ports' => $consumers];
        $json('contracts/'.$owner.'/http/v1/operations.json', ['owner' => $owner, 'operations' => [$operation]]);
        foreach (['request', 'response'] as $kind) {
            $json('contracts/'.$owner.'/http/v1/'.$kind.'.schema.json', new stdClass);
        }
    }
    $json('contracts/_shared/error.schema.json', new stdClass);
    $json('architecture/manifests/profiles.json', ['profiles' => []]);
    $json('architecture/manifests/modules.json', ['modules' => $records]);
    $json('architecture/manifests/capabilities.json', ['schema_version' => 1, 'capabilities' => []]);
    $withoutOwnership = contextArtifacts($temporary, $services, $modules, $records);
    $expect($withoutOwnership['modules']['Journal']['owns_tables'] === ['lsn_assignments'], 'missing ownership catalog falls back to explicit module tables');
    $json('architecture/manifests/data-ownership.json', [
        'objects' => [
            ['kind' => 'table', 'name' => 'jrn_marks', 'owner_service' => 'school', 'owner_module' => 'Journal'],
        ],
        'migrations' => [],
    ]);

    $artifacts = contextArtifacts($temporary, $services, $modules, $records);
    $graph = json_decode(contextJson($artifacts['dependencies']), true, flags: JSON_THROW_ON_ERROR);
    $card = $artifacts['modules']['Journal'];
    $expect($card['owns_tables'] === ['jrn_marks', 'lsn_assignments'], 'module card combines ownership catalog and explicit module tables');
    $expect($graph['modules']['Journal']['local'] === ['SchoolOrg'], 'local edges use production Composer requirements of the same service');
    $expect(count($graph['modules']['Journal']['remote']) === 1, 'remote ports are attributed to a module and deduplicated');
    $expect($graph['services']['school']['consumes']['http'] === ['identity' => ['identity.account_reader.exists']], 'HTTP owners come from provides');
    $expect(in_array(['from' => 'identity', 'to' => 'school', 'kind' => 'event', 'count' => 1], $artifacts['dependencies']['edges'], true), 'event owners come from provides rather than event prefixes');
    $expect($card['handlers'] === ['school.visibility.check'], 'literal handlers ignore comments, embedded code and container bindings');
    $expect($card['events_produced'] === ['journal.mark.published'], 'produced events belong to the module prefix');
    $expect($card['tests'] === ['Unit' => 1, 'Feature' => 1, 'Integration' => 1], 'nested test files counted for each contour');
    $reordered = contextArtifacts($temporary, array_reverse($services, true), array_reverse($modules, true), array_reverse($records));
    $expect(contextJson($artifacts) === contextJson($reordered), 'source iteration order cannot change generated bytes');
    $expect(str_contains(contextJson($artifacts['dependencies']), '"http": {}'), 'empty consumption maps are JSON objects');

    $run(['workspace', 'manifest', '--write']);
    $run(['workspace', 'manifest', '--check']);
    $json('architecture/generated/modules/Removed.json', []);
    $before = hash_file('sha256', $temporary.'/architecture/generated/modules/Removed.json');
    $output = $run(['workspace', 'manifest', '--check'], 1);
    $expect(str_contains($output, 'architecture/generated/modules/Removed.json') && $before === hash_file('sha256', $temporary.'/architecture/generated/modules/Removed.json'), 'check detects obsolete cards without writing');
    $run(['workspace', 'manifest', '--write']);
    $expect(! file_exists($temporary.'/architecture/generated/modules/Removed.json'), 'write removes only obsolete generated cards');
    $put('architecture/generated/modules/Journal.json', '{}');
    $output = $run(['workspace', 'manifest', '--check'], 1);
    $expect(str_contains($output, 'architecture/generated/modules/Journal.json'), 'check detects modified module card');
    $run(['workspace', 'manifest', '--write']);
    unlink($temporary.'/architecture/generated/dependencies.json');
    $run(['workspace', 'manifest', '--check'], 1);
    $run(['workspace', 'manifest', '--write']);
    unlink($temporary.'/architecture/generated/dependencies.json');
    mkdir($temporary.'/architecture/generated/dependencies.json');
    $run(['workspace', 'manifest', '--write'], 1);
    rmdir($temporary.'/architecture/generated/dependencies.json');
    $run(['workspace', 'manifest', '--write']);

    $run(['context-pack', 'Journal', '--task=P2.5']);
    $pack = $temporary.'/.context/P2.5';
    $files = array_map('basename', glob($pack.'/*'));
    sort($files);
    $expect($files === ['context.md', 'contracts.json', 'dependencies.json', 'entrypoints.txt', 'migrations.txt', 'module.json', 'owned-tables.json', 'service.json', 'tests.txt'], 'pack contains exactly the nine required files');
    $expect(file_get_contents($pack.'/context.md') === file_get_contents($temporary.'/modules/school/Journal/CONTEXT.md'), 'passport copied byte for byte');
    $expect(json_decode((string) file_get_contents($pack.'/service.json'))->processes->http instanceof stdClass, 'pack preserves empty service process objects');
    $expect(readJson($pack.'/module.json')['module'] === 'Journal', 'pack includes generated module card');
    $expect(readJson($pack.'/owned-tables.json') === ['jrn_marks', 'lsn_assignments'], 'pack owns tables from both manifests');
    $contracts = readJson($pack.'/contracts.json')['operations'];
    $expect(array_column($contracts, 'id') === ['identity.account_reader.exists', 'school.visibility.check'], 'pack selects served and consumed operations');
    foreach ($contracts as $operation) {
        foreach ([$operation['request'], ...array_values($operation['responses'])] as $path) {
            $expect(is_file($temporary.'/'.$path), 'schema reference is workspace-relative: '.$path);
        }
    }
    $dependencies = readJson($pack.'/dependencies.json');
    $expect($dependencies['edges'] === [['count' => 1, 'from' => 'school', 'kind' => 'http', 'to' => 'identity']], 'pack edges count only this module operations, excluding other modules and service event edges');
    $expect(file_get_contents($pack.'/tests.txt') === "tools/bin/suite school Journal unit\ntools/bin/suite school Journal application\ntools/bin/suite school Journal integration\n", 'pack provides all suite commands');
    $expect(count(file($pack.'/entrypoints.txt')) === 3 && count(file($pack.'/migrations.txt')) === 1, 'pack discovers routes, console commands, handlers and migrations');
    $snapshot = [];
    foreach ($files as $file) {
        $snapshot[$file] = hash_file('sha256', $pack.'/'.$file);
    }
    $run(['context-pack', 'Journal', '--out='.$temporary.'/custom pack']);
    foreach ($snapshot as $file => $hash) {
        $expect(hash_file('sha256', $temporary.'/custom pack/'.$file) === $hash, 'explicit output is byte stable: '.$file);
    }
    $run(['context-pack', 'Journal']);
    $expect(is_file($temporary.'/.context/Journal/module.json'), 'default output uses module name');
    $run(['context-pack', 'Journal', '--compact', '--task=P2.5-compact']);
    $compact = $temporary.'/.context/P2.5-compact';
    $expect(scandir($compact) === ['.', '..', 'slice.json', 'summary.md'], 'compact pack writes only the two requested files');
    $slice = readJson($compact.'/slice.json');
    $expect($slice['schema_version'] === 'edufy.ctx-slice.v1' && $slice['tables']['manifest_slice'] === ['jrn_marks', 'lsn_assignments'],
        'compact pack keeps the same owned tables as the full pack');
    $expect($slice['coverage']['freshness'] === 'missing', 'compact pack works with JSON metadata before AST facts exist');
    $expect(filesize($compact.'/slice.json') <= 12000 && filesize($compact.'/summary.md') <= 4000,
        'compact pack meets both size budgets');
    $run(['context-pack', 'Journal', '--compact=true'], 64);
    $run(['context-pack', 'Journal', '--task=../escape'], 64);
    $run(['context-pack', 'Journal', '--out'], 64);
    $run(['context-pack', 'Journal', '--unknown'], 64);
    $run(['context-pack', 'Removed'], 64);
    $put('unwritable', 'file');
    $run(['context-pack', 'Journal', '--out='.$temporary.'/unwritable/pack'], 1);
    unlink($temporary.'/modules/school/Journal/CONTEXT.md');
    $run(['context-pack', 'Journal', '--out='.$temporary.'/missing-passport'], 1);
    $expect(! is_dir($temporary.'/missing-passport'), 'missing passport fails before writing pack');

    // Every real module must be packable, including modules without handlers or remote ports.
    $manifest = readJson(root().'/architecture/manifests/modules.json');
    $expect(count(glob(root().'/architecture/generated/modules/*.json')) === count($manifest['modules']), 'repository has exactly one generated card per module');
    foreach ($manifest['modules'] as $record) {
        $output = $temporary.'/actual/'.$record['name'];
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(root().'/tools/bin/context-pack').' '
            .escapeshellarg($record['name']).' '.escapeshellarg('--out='.$output);
        exec($command.' 2>&1', $messages, $exit);
        $expect($exit === 0, 'real module packs successfully: '.$record['name'].' '.implode(' ', $messages));
        $expect(readJson($output.'/module.json') === readJson(root().'/architecture/generated/modules/'.$record['name'].'.json'), 'real pack card matches generated metadata: '.$record['name']);
        unset($messages);
    }
    echo 'workspace context: '.$passed." assertions PASS\n";
} finally {
    if (is_dir($temporary)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($temporary);
    }
}
