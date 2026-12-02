<?php

declare(strict_types=1);

namespace EdufyTools\CtxTest;

require_once __DIR__.'/../bin/lib/context-view.php';

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

use function EdufyTools\astFactsFingerprints;
use function EdufyTools\ctxJson;
use function EdufyTools\ctxSlice;
use function EdufyTools\encodeJson;
use function EdufyTools\readJson;
use function EdufyTools\writeContextFile;

function runCommand(array $command): array
{
    $start = hrtime(true);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($process === false) {
        throw new RuntimeException('Cannot run '.implode(' ', $command));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'ms' => (hrtime(true) - $start) / 1e6];
}

/** The latency budget applies to a warm filesystem. Retry only a successful slow sample. */
function warmLatency(array $command, array $result): float
{
    $best = $result['ms'];
    for ($attempt = 0; $attempt < 2 && $result['exit'] === 0 && $best >= 150; $attempt++) {
        $result = runCommand($command);
        if ($result['exit'] === 0) {
            $best = min($best, $result['ms']);
        }
    }

    return $best;
}

function withFixture(callable $verify): void
{
    $directory = sys_get_temp_dir().'/edufy-ctx-'.bin2hex(random_bytes(8));
    mkdir($directory);
    try {
        $verify($directory);
    } finally {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}

/** Isolated fixture with actual v1 fingerprints, a Wire registration, dispatched receiver and FSM callback. */
function withCapabilityFixture(string $root, callable $verify): void
{
    withFixture(static function (string $directory) use ($root, $verify): void {
        foreach (['tools/bin/capabilities', 'tools/bin/lib/context-view.php', 'tools/bin/lib/ast-facts.php', 'tools/bin/lib/workspace.php'] as $path) {
            writeContextFile($directory.'/'.$path, (string) file_get_contents($root.'/'.$path));
        }
        $json = static function (string $file, array $document) use ($directory): void {
            writeContextFile($directory.'/'.$file, encodeJson($document, 2));
        };
        $json('apps/fixture/service.json', ['id' => 'fixture', 'kind' => 'owner', 'modules' => ['Fixture']]);
        $json('modules/fixture/Fixture/composer.json', ['name' => 'edufy/fixture', 'autoload' => ['psr-4' => ['Fixture\\' => 'src/']]]);
        $json('apps/fixture/composer.lock', []);
        $json('tools/composer.lock', []);
        writeContextFile($directory.'/tools/phpstan/ast-facts.neon', "parameters:\n");
        $file = 'modules/fixture/Fixture/src/Scenario.php';
        writeContextFile($directory.'/'.$file, "<?php\n");
        $cap = 'fixture.application.run.execute';
        $callbackCap = 'fixture.application.record.execute';
        $foreignCap = 'fixture.application.foreign.execute';
        $catalog = ['schema_version' => 1, 'capabilities' => array_fill_keys([$cap, $callbackCap, $foreignCap],
            ['available' => false, 'owner' => 'fixture', 'reason' => 'pending'])];
        $json('architecture/manifests/capabilities.json', $catalog);
        $json('architecture/manifests/data-ownership.json', ['objects' => [
            ['kind' => 'table', 'name' => 'ledger', 'schema' => 'fixture', 'owner_service' => 'fixture', 'owner_module' => 'Fixture'],
            ['kind' => 'table', 'name' => 'ledger', 'schema' => 'other', 'owner_service' => 'other', 'owner_module' => 'Other'],
        ]]);
        $edge = static fn (string $from, string $to, string $kind = 'method'): array => ['file' => $file, 'line' => 6, 'from' => $from, 'to' => $to, 'kind' => $kind, 'commit_boundary' => false];
        $guard = static fn (string $caller, string $id): array => ['file' => $file, 'line' => 8, 'caller' => $caller, 'capability_id' => $id, 'kind' => 'owner_require'];
        $bind = static fn (string $port, string $concrete, bool $live): array => [
            'file' => $file, 'line' => 5, 'abstract' => $port, 'binding_kind' => $live ? 'live_only' : 'unavailable_only',
            'concretes' => [$concrete], 'live_concretes' => $live ? [$concrete] : [], 'unavailable_concretes' => $live ? [] : [$concrete],
        ];
        $facts = [
            'schema_version' => 'edufy.ast-facts.v1', 'service' => 'fixture', 'kind' => 'owner', 'modules' => ['Fixture'],
            'fingerprints' => astFactsFingerprints($directory, 'fixture'), 'coverage' => ['status' => 'complete', 'gaps' => []],
            'wire_handlers' => [['file' => $file, 'line' => 3, 'operation_id' => 'fixture.run', 'resolution' => 'resolved', 'slots' => [
                'handler' => [['class' => 'Fixture\\Handler', 'method' => 'run', 'wrapped_in' => ['DB::transaction']]],
                'authorizer' => [['class' => 'Fixture\\Authorizer', 'method' => 'check', 'wrapped_in' => []]],
            ]]],
            'container_bindings' => [
                $bind('Fixture\\Port', 'Fixture\\Worker', true), $bind('Fixture\\SecondPort', 'Fixture\\Unavailable\\Second', false),
                $bind('Fixture\\ThirdPort', 'Fixture\\Third', true),
            ],
            'table_accesses' => [
                ['file' => $file, 'line' => 8, 'kind' => 'eloquent_model', 'table' => 'fixture.ledger', 'symbol' => 'Fixture\\Ledger'],
                ['file' => $file, 'line' => 9, 'kind' => 'query_builder', 'table' => 'other.ledger', 'symbol' => 'Fixture\\Foreign::write'],
            ],
            'call_edges' => [
                $edge('Fixture\\Handler::run', 'Fixture\\Port::run'),
                $edge('Fixture\\Worker::run', 'fixture.record', 'fsm_fire'),
                $edge('fixture.record', 'Fixture\\Transition::record'),
                $edge('Fixture\\Worker::run', 'Fixture\\Ledger::query', 'static'),
                $edge('Fixture\\Worker::run', 'Fixture\\SecondPort::run'),
                $edge('Fixture\\Worker::run', 'Fixture\\ThirdPort::run'),
            ],
            'capability_uses' => [$guard('Fixture\\Authorizer::check', $cap), $guard('Fixture\\Transition::record', $callbackCap),
                $guard('Fixture\\Foreign::write', $foreignCap)],
        ];
        $json('architecture/generated/ast-facts/fixture.json', $facts);
        $json('contracts/fixture/http/v1/operations.json', ['owner' => 'fixture', 'operations' => [
            ['id' => 'fixture.run', 'kind' => 'command', 'request' => 'run.json', 'responses' => [], 'ports' => [[
                'consumer_service' => 'fixture', 'consumer_module' => 'Fixture', 'port' => 'Fixture\\DeclaredPort', 'method' => 'run',
            ]]],
        ]]);
        $json('architecture/manifests/modules.json', ['modules' => [[
            'name' => 'Fixture', 'service' => 'fixture', 'namespace' => 'Fixture\\',
            'passport' => 'modules/fixture/Fixture/CONTEXT.md',
        ]]]);
        $json('architecture/generated/modules/Fixture.json', ['handlers' => ['fixture.run'], 'owns_tables' => ['ledger']]);
        $json('architecture/generated/dependencies.json', ['modules' => []]);

        $verify($directory, $facts, $catalog);
    });
}

function checkRefusal(string $directory, string $name, array $facts): array
{
    $factsPath = $directory.'/architecture/generated/ast-facts/fixture.json';
    if ($name === 'missing') {
        unlink($factsPath);
    } else {
        writeContextFile($factsPath, encodeJson($facts));
    }
    $catalog = $directory.'/architecture/manifests/capabilities.json';
    $before = file_get_contents($catalog);
    $path = [PHP_BINARY, $directory.'/tools/bin/capabilities', 'path', 'fixture', 'fixture.run'];

    return [
        'enable' => runCommand([...$path, '--enable', '--reason=regression']),
        'read' => runCommand([...$path, '--json']),
        'unchanged' => $before === file_get_contents($catalog),
    ];
}

function verifyCtx(string $root): void
{
    $expect = static function (bool $condition, string $description): void {
        if (! $condition) {
            throw new RuntimeException('FAIL '.$description);
        }
        echo 'PASS '.$description.PHP_EOL;
    };
    $decode = static fn (array $result): array => json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
    $command = static fn (string $action, string $target): array => [PHP_BINARY, $root.'/tools/bin/ctx', $action, $target, '--json'];
    $cli = static fn (string $action, string $target): array => runCommand($command($action, $target));

    $table = $cli('locate', 'jrn_marks');
    $hits = $decode($table)['hits'];
    $expect($table['exit'] === 0 && count($hits) === 1 && $hits[0]['kind'] === 'table' && $hits[0]['match'] === 'exact'
        && $hits[0]['owner_service'] === 'school' && $hits[0]['owner_module'] === 'Journal'
        && $hits[0]['models'][0]['symbol'] === 'Journal\\Domain\\Models\\Mark'
        && str_ends_with($hits[0]['migration'], '_create_jrn_marks_table.php'), 'jrn_marks owner, model and migration');
    $tableMs = warmLatency($command('locate', 'jrn_marks'), $table);
    $expect($tableMs < 150, sprintf('L1 table lookup %.1f ms', $tableMs));
    $op = $cli('locate', 'ai.runs.decide');
    $wire = $decode($op)['hits'][0];
    $expect($op['exit'] === 0 && $wire['kind'] === 'wire_operation' && $wire['owner_service'] === 'ai'
        && $wire['owner_module'] === 'AiCore' && $wire['handler'] === 'AiCore\\Presentation\\Internal\\RunsHandlers::decide'
        && $wire['consumers'] === ['school:Journal'], 'Wire locator resolves handler and consumers from metadata');
    $opMs = warmLatency($command('locate', 'ai.runs.decide'), $op);
    $expect($opMs < 150, sprintf('L1 operation lookup %.1f ms', $opMs));
    $event = $decode($cli('locate', 'journal.mark.pub'))['hits'][0];
    $expect($event['kind'] === 'event' && $event['match'] === 'prefix' && $event['consumers'] === ['notifications'], 'event prefix and subscribers');
    $symbols = $decode($cli('locate', 'RunsHandlers'))['hits'];
    $expect($symbols[0]['kind'] === 'symbol' && $symbols[0]['id'] === 'AiCore\\Presentation\\Internal\\RunsHandlers', 'short PHP symbol exact match');
    $reference = $decode($cli('locate', 'Journal\\Contracts\\ParentDigestReader::openDisputeCount'))['hits'][0];
    $expect($reference['location_kind'] === 'reference' && str_starts_with($reference['file'], 'modules/school/Analytics/')
        && $reference['owner_service'] === 'school' && $reference['owner_module'] === 'Journal'
        && $reference['next_command'] === 'php tools/bin/ctx slice Journal', 'a reference keeps the call site and resolves the symbol owner');
    $expect($decode($cli('locate', 'Journal'))['hits'][0]['kind'] === 'module', 'module exact match before symbol prefixes');
    $expect($decode($cli('locate', 'school'))['hits'][0]['kind'] === 'service', 'service exact match before prefixes');
    $unknown = $cli('locate', 't24_missing_target');
    $miss = $decode($unknown);
    $expect($unknown['exit'] === 1 && $miss['hits'] === []
        && $miss['freshness']['checked_services'] === [] && $miss['freshness']['status'] === 'unverified'
        && $unknown['ms'] < 150, sprintf('empty locate reports unverified freshness in %.1f ms', $unknown['ms']));
    $caps = [PHP_BINARY, $root.'/tools/bin/capabilities', 'path', 'content'];
    $method = 'PublicationGuards::canPublish';
    $ambiguous = runCommand([...$caps, $method]);
    $expect($ambiguous['exit'] !== 0 && str_contains($ambiguous['stderr'], 'FQCN')
        && str_contains($ambiguous['stderr'], 'Content\Publication\\'.$method)
        && str_contains($ambiguous['stderr'], 'Knowledge\Publication\\'.$method), 'ambiguous method reports both qualified matches');
    $unknown = $cli('slice', 't24_missing_target');
    $expect($unknown['exit'] === 1 && $unknown['stdout'] === '' && str_contains($unknown['stderr'], 'unknown slice target'), 'unknown slice reports on stderr');

    $result = $cli('slice', 'ai.runs.decide');
    $slice = $decode($result);
    $binding = $slice['entrypoints']['wire_binding'];
    $boundary = $slice['commit_boundaries'][0];
    $expect($result['exit'] === 0 && $slice['schema_version'] === 'edufy.ctx-slice.v1'
        && $binding['handler'] === $wire['handler']
        && $boundary['wrapper'] === 'DB::transaction' && $boundary['wraps'] === $wire['handler']
        && in_array($boundary['location'], [$wire['file'].':'.$binding['line'], $wire['file'].':'.($binding['line'] + 1)], true)
        && in_array('tools/bin/suite school Journal application', $slice['tests']['consumer_commands'], true), 'operation slice exposes paths, handler, transaction and consumer tests');
    $sliceMs = warmLatency($command('slice', 'ai.runs.decide'), $result);
    $expect($sliceMs < 150 && strlen($result['stdout']) <= 12000,
        sprintf('L2 operation slice %.1f ms, %d bytes', $sliceMs, strlen($result['stdout'])));
    $tiers = ['declared_in_catalog', 'bound_unavailable', 'bound_live', 'tested_with_double', 'verified_in_live_env'];
    foreach ([...$slice['ports'], ...$slice['capabilities'], ...$slice['commit_boundaries']] as $row) {
        if (! in_array($row['evidence_tier'] ?? null, $tiers, true)) {
            throw new RuntimeException('Invalid evidence tier in '.ctxJson($row));
        }
    }
    $ports = array_column($slice['ports'], null, 'port');
    $consent = $ports['AiCore\\Application\\Ports\\Identity\\ConsentService'];
    $expect($consent['evidence_tier'] === 'bound_live' && $consent['unavailable_evidence_tier'] === 'bound_unavailable'
        && count($consent['live_concretes']) === 1 && count($consent['unavailable_concretes']) === 1
        && $ports['Journal\\Application\\Ports\\Ai\\TaskConfirmation']['evidence_tier'] === 'declared_in_catalog',
        'live and unavailable branches are explicit and catalog declarations do not imply a binding');
    $journal = $decode($cli('slice', 'Journal'));
    $expect(in_array('jrn_marks', $journal['tables']['manifest_slice'], true) && $journal['files_to_read_l3'] !== []
        && $journal['tests']['scoped_command'] === 'tools/bin/suite school Journal application', 'Journal includes owned marks, tests and source paths');
    $expect($decode($cli('slice', 'school:Journal'))['target_kind'] === 'scenario'
        && str_contains($decode($cli('slice', 'JournalWorkflowTest'))['tests']['scoped_command'], 'JournalWorkflowTest'),
        'service:Module and acceptance selector resolve as scenarios');
    $mapped = $cli('slice', 'k2-binding');
    $scenario = $decode($mapped);
    $expect($mapped['exit'] === 0 && $scenario['target_kind'] === 'scenario' && $scenario['service'] === null && $scenario['module'] === null
        && $scenario['files_to_read_l3'] === ['tools/tests/k2-binding.php']
        && $scenario['tests']['scoped_command'] === 'php tools/bin/lib/probe-results.php k2-binding {receipt}'
        && $scenario['coverage']['freshness'] === 'not_applicable', 'mapped acceptance without a module exposes its registered path and command');

    withFixture(static function (string $directory) use ($root, $expect, $journal, $decode): void {
        $guard = $directory.'/no-popen.php';
        writeContextFile($guard, <<<'PHP'
            <?php
            namespace EdufyTools;

            function popen(string $command, string $mode): never
            {
                throw new \LogicException('Context tried to launch a child process');
            }
            PHP);
        $php = [PHP_BINARY, '-d', 'auto_prepend_file='.$guard, '-d', 'disable_functions=exec,proc_open,shell_exec,system,passthru,pcntl_exec'];
        $locate = runCommand([...$php, $root.'/tools/bin/ctx', 'locate', 'jrn_marks', '--json']);
        $slice = runCommand([...$php, $root.'/tools/bin/ctx', 'slice', 'Journal', '--json']);
        $expect($locate['exit'] === 0 && $decode($locate)['freshness']['status'] === 'fresh'
            && $slice['exit'] === 0 && $decode($slice)['coverage']['freshness'] === 'fresh', 'locate and slice verify fresh AST in process');

        $out = $directory.'/pack';
        $full = runCommand([PHP_BINARY, $root.'/tools/bin/context-pack', 'Journal', '--out='.$out]);
        $expect($full['exit'] === 0 && count(scandir($out)) === 11, 'full pack starts with nine artifacts');
        $compact = [...$php, $root.'/tools/bin/context-pack', 'Journal', '--compact', '--out='.$out];
        $pack = runCommand($compact);
        $slice = $out.'/slice.json';
        $summary = $out.'/summary.md';
        $expect($pack['exit'] === 0 && scandir($out) === ['.', '..', 'slice.json', 'summary.md']
            && file_get_contents($slice) === ctxJson($journal) && filesize($slice) <= 12000 && filesize($summary) <= 4000,
            sprintf('compact pack replaces full artifacts in %.1f ms, %d-byte slice, %d-byte summary', $pack['ms'], filesize($slice), filesize($summary)));
        $packMs = warmLatency($compact, $pack);
        $expect($packMs < 150, sprintf('warm compact pack %.1f ms', $packMs));
        writeContextFile($out.'/service.json', 'source manifest');
        writeContextFile($out.'/notes.txt', 'keep');
        $retry = runCommand($compact);
        $expect($retry['exit'] === 0 && file_get_contents($out.'/service.json') === 'source manifest' && file_get_contents($out.'/notes.txt') === 'keep', 'compact retry preserves unrelated output files');
    });

    withCapabilityFixture($root, static function (string $directory, array $facts) use ($expect, $decode): void {
        $scenarios = static fn (array $scenarios): array => ['contours' => [['contour' => 'fixture', 'scenarios' => $scenarios]]];
        $record = ['scenario' => 'Fixture', 'selector' => 'FixtureTest', 'path' => 'modules/fixture/Fixture/tests/Feature/FixtureTest.php', 'disposition' => 'mapped'];
        writeContextFile($directory.'/tools/tests/release-acceptance.json', ctxJson($scenarios([
            $record + ['binding_mode' => 'double', 'port' => 'Fixture\\Port'],
            $record + ['binding_mode' => 'live', 'operation_id' => 'fixture.run', 'receipt' => 'receipt.json'],
            $record + ['binding_mode' => 'mixed', 'port' => 'Fixture\\SecondPort'],
        ])));
        writeContextFile($directory.'/receipt.json', ctxJson(['exit_code' => 0, 'status' => 'passed', 'binding_mode' => 'live']));
        $slice = ctxSlice($directory, 'fixture.run');
        $ports = array_column($slice['ports'], 'evidence_tier', 'port');
        $expect($ports === [
            'Fixture\\Port' => 'tested_with_double', 'Fixture\\SecondPort' => 'bound_unavailable',
            'Fixture\\ThirdPort' => 'bound_live', 'Fixture\\DeclaredPort' => 'declared_in_catalog',
        ] && $slice['entrypoints']['wire_binding']['evidence_tier'] === 'verified_in_live_env', 'all five evidence tiers with explicit subject-bound proof');
        writeContextFile($directory.'/receipt.json', ctxJson(['exit_code' => 1, 'status' => 'failed', 'binding_mode' => 'live']));
        $expect(ctxSlice($directory, 'fixture.run')['entrypoints']['wire_binding']['evidence_tier'] === 'bound_live',
            'failed live receipt does not upgrade the evidence');

        $caps = [PHP_BINARY, $directory.'/tools/bin/capabilities'];
        $report = $decode(runCommand([...$caps, 'path', 'fixture', 'fixture.run', '--json']));
        $expect(count($report['capabilities']) === 2 && $report['tables'] === ['fixture.ledger' => 'Ledger::query']
            && $report['foreign_tables'] === [], 'traversal follows Wire authorizer, container binding, FSM callback and Eloquent table');
        $operationsPath = $directory.'/contracts/fixture/http/v1/operations.json';
        $operations = readJson($operationsPath);
        $operations['operations'][0]['ports'][] = ['consumer_service' => 'other', 'consumer_module' => 'Other',
            'port' => 'Other\Port', 'method' => 'run'];
        writeContextFile($operationsPath, ctxJson($operations));
        $consumer = $facts;
        $consumer['service'] = 'other';
        $consumer['container_bindings'][0]['abstract'] = 'Other\Port';
        writeContextFile($directory.'/architecture/generated/ast-facts/other.json', ctxJson($consumer));
        $stale = ctxSlice($directory, 'fixture.run');
        $expect($stale['coverage']['freshness'] === 'stale'
            && array_column($stale['ports'], 'evidence_tier', 'port')['Other\Port'] === 'declared_in_catalog',
            'stale consumer AST cannot establish a live port binding');

        $manifest = $directory.'/architecture/manifests/capabilities.json';
        $before = file_get_contents($manifest);
        $foreign = runCommand([...$caps, 'path', 'fixture', 'Foreign::write', '--enable', '--reason=test']);
        $expect($foreign['exit'] === 1 && str_contains($foreign['stderr'], 'foreign tables reached: other.ledger')
            && $before === file_get_contents($manifest), 'qualifying a local table name with a foreign schema refuses enable');

        foreach (['sources_sha256', 'config_sha256', 'vendor_sha256', 'partial', 'gaps', 'schema', 'missing'] as $case) {
            $bad = $facts;
            match ($case) {
                'sources_sha256', 'config_sha256', 'vendor_sha256' => $bad['fingerprints'][$case] = str_repeat('0', 64),
                'partial' => $bad['coverage']['status'] = 'partial',
                'gaps' => $bad['coverage']['gaps'][] = ['reason' => 'unknown receiver'],
                'schema' => $bad['schema_version'] = 'edufy.ast-facts.v0',
                'missing' => null,
            };
            ['enable' => $enable, 'read' => $read, 'unchanged' => $unchanged] = checkRefusal($directory, $case, $bad);
            $expect($enable['exit'] === 1 && str_contains($enable['stderr'],
                'refusing --enable because ast-facts/fixture.json is stale or incomplete; run tools/bin/isolation fixture --emit-ast-facts') && $unchanged,
                'fail closed and preserve catalog bytes for '.$case);
            $expect($read['exit'] === 0 && str_contains($read['stderr'], 'WARNING: ast-facts stale/incomplete')
                && isset($decode($read)['freshness'], $decode($read)['coverage']), 'read-only report remains available for '.$case);
        }

        writeContextFile($directory.'/architecture/generated/ast-facts/fixture.json', encodeJson($facts));
        writeContextFile($directory.'/test.log', "Capability unavailable: fixture.application.record.execute\n");
        $log = runCommand([...$caps, 'enable-from-log', 'fixture', $directory.'/test.log', '--reason=fixture $1 "quote"']);
        $entries = readJson($manifest)['capabilities'];
        $expect($log['exit'] === 0 && $entries['fixture.application.record.execute']['available'] === true
            && $entries['fixture.application.record.execute']['reason'] === 'fixture $1 "quote"'
            && $entries['fixture.application.foreign.execute']['available'] === false, 'enable-from-log resolves AST guard and preserves the literal reason');
    });
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    verifyCtx(dirname(__DIR__, 2));
}
