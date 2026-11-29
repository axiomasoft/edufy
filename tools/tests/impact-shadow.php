<?php

declare(strict_types=1);

// Actual impact CLI over disposable Git histories; no vendor, Docker, DB or workspace mutations.
$root = dirname(__DIR__, 2);
$temporary = sys_get_temp_dir().'/edufy-impact-shadow-'.bin2hex(random_bytes(6));
$evidence = getenv('IMPACT_SHADOW_EVIDENCE_DIR') ?: $temporary.'/evidence';
mkdir($temporary);
if (file_exists($evidence) || ! mkdir($evidence, 0777, true)) {
    throw new RuntimeException('evidence directory must be new');
}
$sequence = $passed = 0;
function ensure(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
function put(string $path, string $body): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $body);
}
function document(string $path, array $body): void
{
    put($path, json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}
function run(string $directory, array $command, int $expected = 0): array
{
    global $evidence, $sequence;
    $start = hrtime(true);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
    ensure(is_resource($process), 'cannot start command');
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $result = compact('command', 'exit', 'stdout', 'stderr') + ['elapsed_ms' => (hrtime(true) - $start) / 1e6];
    file_put_contents($evidence.'/'.sprintf('%04d', ++$sequence).'.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    ensure($exit === $expected, 'unexpected exit: '.json_encode($result));

    return $result;
}
function git(string $directory, array $arguments): string
{
    return trim(run($directory, ['git', '-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false', ...$arguments])['stdout']);
}
function commit(string $directory): string
{
    git($directory, ['add', '-A']);
    git($directory, ['commit', '--quiet', '-m', 'fixture change']);

    return git($directory, ['rev-parse', 'HEAD']);
}
function fixture(string $name): string
{
    global $temporary, $seed;
    $directory = $temporary.'/'.$name;
    mkdir($directory);
    run($temporary, ['cp', '-a', $seed.'/.', $directory]);

    return $directory;
}
function select(string $directory, array $arguments): array
{
    return json_decode(run($directory, ['php', 'tools/bin/impact', ...$arguments])['stdout'], true, 512, JSON_THROW_ON_ERROR);
}
function hasEdge(array $shadow, string $kind, ?array $snapshots = null): bool
{
    foreach ($shadow['edges'] as $edge) {
        if ($edge['kind'] === $kind && ($snapshots === null || $edge['snapshots'] === $snapshots)) {
            return true;
        }
    }

    return false;
}
function pass(string $name): void
{
    global $passed;
    $passed++;
    echo 'PASS '.$name."\n";
}
try {
    $seed = $temporary.'/seed';
    mkdir($seed);
    foreach (['tools/bin/impact', 'tools/bin/lib/workspace.php', 'tools/bin/lib/test-ledger.php', 'tools/bin/lib/impact-shadow.php', 'tools/bin/lib/ast-facts.php',
        'architecture/ledger/test-migration.json'] as $path) {
        put($seed.'/'.$path, file_get_contents($root.'/'.$path));
    }
    $owners = ['identity' => ['Identity'], 'school' => ['Journal', 'Clubs'], 'ai' => ['AiCore'], 'content' => ['ContentStudio']];
    foreach ($owners as $id => $names) {
        $service = ['id' => $id, 'modules' => $names, 'provides' => ['http' => [], 'events' => []], 'consumes' => ['http' => [], 'events' => []]];
        if ($id === 'identity') {
            $service['provides'] = ['http' => ['identity.read'], 'events' => ['identity.changed']];
        } elseif ($id === 'content') {
            $service['consumes'] = ['http' => ['identity.read'], 'events' => ['identity.changed']];
        }
        document($seed.'/apps/'.$id.'/service.json', $service);
        foreach ($names as $name) {
            $manifest = ['name' => 'edufy/'.strtolower($name), 'require' => [], 'extra' => ['edufy' => ['depends_on' => []]]];
            if ($name === 'Clubs') {
                $manifest['require']['edufy/journal'] = '*';
            }
            document($seed.'/modules/'.$id.'/'.$name.'/composer.json', $manifest);
            put($seed.'/modules/'.$id.'/'.$name.'/src/Existing.php', '<?php // original');
        }
    }
    document($seed.'/modules/ai/AiCore/tests/owner-boundaries.json', ['tests' => [['class' => 'ConsumerFaultTest', 'owners' => ['identity', 'ai']]]]);
    document($seed.'/contracts/identity/http/v1/operations.json', ['owner' => 'identity', 'operations' => [
        ['id' => 'identity.read', 'ports' => [['consumer_service' => 'school', 'consumer_module' => 'Journal']]],
    ]]);
    document($seed.'/architecture/generated/dependencies.json', ['edges' => []]);
    git($seed, ['init', '--quiet', '--template=']);
    git($seed, ['config', 'user.name', 'Impact shadow fixture']);
    git($seed, ['config', 'user.email', 'fixture@example.invalid']);
    $base = commit($seed);
    $identity = 'modules/identity/Identity/src/Existing.php';
    $journal = 'modules/school/Journal/src/Existing.php';

    $directory = fixture('implementation-owner');
    put($directory.'/'.$identity, '<?php // producer fault');
    $head = commit($directory);
    $legacy = select($directory, [$base, $head]);
    $summary = select($directory, [$base, $head, '--shadow', '--scope=pr']);
    $shadow = $summary['shadow'];
    unset($summary['shadow']);
    ensure($legacy === $summary && $legacy['services'] === ['identity'], 'legacy outputs changed');
    foreach (['identity:Identity', 'ai:AiCore', 'content:ContentStudio', 'school:Journal', 'school:Clubs'] as $module) {
        ensure(in_array($module, $shadow['modules'], true), 'consumer fault scenario missing: '.$module);
    }
    foreach (['fixture-owners', 'http', 'event', 'contract-port', 'module-require'] as $kind) {
        ensure(hasEdge($shadow, $kind), 'missing reason edge: '.$kind);
    }
    ensure(! $shadow['full'] && $shadow['advisory_only'], 'unexpected implementation selection');
    pass('implementation owner reaches fixture, HTTP, event, contract-port and local consumers; legacy unchanged');

    $directory = fixture('contract-without-graph');
    $path = 'contracts/identity/http/v1/operations.json';
    $catalog = json_decode(file_get_contents($directory.'/'.$path), true);
    $catalog['operations'][0]['description'] = 'Changed operation';
    document($directory.'/'.$path, $catalog);
    $selection = select($directory, [$base, commit($directory), '--shadow']);
    foreach ([$selection, $selection['shadow']] as $result) {
        ensure($result['narrowed_operations'] === []
            && $result['fallbacks'] === ['contract-fallback-incomplete-graph:identity:missing-or-unparseable'], 'missing graph diagnostic');
    }
    ensure(in_array('school:Journal', $selection['shadow']['modules'], true), 'shadow fallback lost declared port');
    pass('missing graph falls back with a diagnostic and retains shadow contract edges');

    $local = fixture('local-consumer');
    put($local.'/'.$journal, '<?php // changed owner');
    $localHead = commit($local);
    $selection = select($local, [$base, $localHead, '--shadow'])['shadow'];
    ensure($selection['modules'] === ['school:Clubs', 'school:Journal'], 'local reverse consumer omitted');
    pass('local dependency reverse edge selects Clubs for implementation-only Journal change');

    foreach (['fixture', 'contract-port'] as $kind) {
        $directory = fixture('same-service-'.$kind);
        // Remove the composer edge so this declaration alone must retain the consumer scenario.
        document($directory.'/modules/school/Clubs/composer.json', ['name' => 'edufy/clubs', 'require' => [], 'extra' => ['edufy' => ['depends_on' => []]]]);
        if ($kind === 'fixture') {
            document($directory.'/modules/school/Clubs/tests/owner-boundaries.json', [
                'tests' => [['class' => 'SameServiceOwnerFaultTest', 'owners' => ['school']]],
            ]);
        } else {
            document($directory.'/contracts/school/http/v1/operations.json', ['owner' => 'school', 'operations' => [
                ['id' => 'school.read', 'ports' => [['consumer_service' => 'school', 'consumer_module' => 'Clubs']]],
            ]]);
        }
        $declaredBase = commit($directory);
        put($directory.'/'.$journal, '<?php // implementation-only owner fault');
        $selection = select($directory, [$declaredBase, commit($directory), '--shadow'])['shadow'];
        ensure($selection['modules'] === ['school:Clubs', 'school:Journal'] && ! $selection['full'], 'same-service consumer omitted: '.$kind);
        $edgeKind = $kind === 'fixture' ? 'fixture-owners' : 'contract-port';
        ensure(hasEdge($selection, $edgeKind, ['baseline', 'candidate']) && ! hasEdge($selection, 'module-require'), 'same-service scenario selected through an unrelated edge: '.$kind);
        pass('same-service '.$kind.' selects consumer without a composer dependency');
    }

    foreach (['fixture' => 'modules/ai/AiCore/tests/owner-boundaries.json', 'local' => 'modules/school/Clubs/composer.json', 'event' => 'apps/content/service.json'] as $kind => $path) {
        $directory = fixture('removed-'.$kind);
        $document = json_decode(file_get_contents($directory.'/'.$path), true);
        if ($kind === 'fixture') {
            $document['tests'] = [];
        } elseif ($kind === 'local') {
            $document['require'] = [];
        } else {
            $document['consumes']['events'] = [];
        }
        document($directory.'/'.$path, $document);
        put($directory.'/'.($kind === 'local' ? $journal : $identity), '<?php // changed owner');
        $selection = select($directory, [$base, commit($directory), '--shadow'])['shadow'];
        $edgeKind = ['fixture' => 'fixture-owners', 'local' => 'module-require', 'event' => 'event'][$kind];
        ensure(hasEdge($selection, $edgeKind, ['baseline']), 'removed edge lost from union: '.$kind);
        pass('removed '.$kind.' edge survives baseline/candidate union');
    }

    $directory = fixture('module-move');
    $school = json_decode(file_get_contents($directory.'/apps/school/service.json'), true);
    $school['modules'] = ['Clubs'];
    document($directory.'/apps/school/service.json', $school);
    $content = json_decode(file_get_contents($directory.'/apps/content/service.json'), true);
    $content['modules'][] = 'Journal';
    document($directory.'/apps/content/service.json', $content);
    rename($directory.'/modules/school/Journal', $directory.'/modules/content/Journal');
    $selection = select($directory, [$base, commit($directory), '--shadow'])['shadow'];
    ensure($selection['full'] && in_array('school:Journal', $selection['modules'], true) && in_array('content:Journal', $selection['modules'], true), 'move did not retain both owners');
    pass('module move keeps baseline/candidate ownership and expands globally');

    foreach (['packages/wire/src/Changed.php', 'architecture/generated/dependencies.json', 'unknown/path.txt'] as $index => $path) {
        $directory = fixture('global-'.$index);
        put($directory.'/'.$path, '{}');
        $selection = select($directory, [$base, commit($directory), '--shadow'])['shadow'];
        ensure($selection['full'] && count($selection['services']) === count($owners), 'unsafe path narrowed: '.$path);
        pass('global/unknown fallback: '.$path);
    }
    pass('stale generated graph without identity edges cannot hide canonical consumer edges (implementation case)');

    foreach ([false, true] as $unsafe) {
        $directory = fixture('native-ledger-'.(int) $unsafe);
        $path = 'modules/school/Clubs/tests/Unit/ShadowNativeTest.php';
        put($directory.'/'.$path, '<?php // native test');
        $ledger = json_decode(file_get_contents($directory.'/architecture/ledger/test-migration.json'));
        $ledger->active->files[] = (object) ['file' => $path, 'status' => 'moved', 'runner_results' => [], 'dependency_scan_exempt' => false, 'original_sha256' => null];
        if ($unsafe) {
            $ledger->active->files[0]->original_sha256 = str_repeat('a', 64);
        }
        put($directory.'/architecture/ledger/test-migration.json', json_encode($ledger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        $selection = select($directory, [$base, commit($directory), '--shadow', '--ledger-base='.$base])['shadow'];
        ensure($unsafe ? $selection['full'] : ! $selection['full'] && $selection['modules'] === ['school:Clubs'], 'native ledger guarantee violated');
        pass($unsafe ? 'editing old ledger rows remains global' : 'proven additive native ledger remains module scoped');
    }

    $directory = fixture('task-dirty-untracked');
    put($directory.'/'.$identity, '<?php // dirty');
    $untracked = 'modules/school/Journal/tests/Unit/NewUntrackedTest.php';
    put($directory.'/'.$untracked, '<?php // untracked');
    $selection = select($directory, [$base, '--shadow', '--scope=task'])['shadow'];
    ensure($selection['candidate'] === 'worktree' && in_array($identity, $selection['changed_paths'], true) && in_array($untracked, $selection['changed_paths'], true), 'task omitted dirty/untracked paths');
    ensure($selection['topology_fingerprints']['baseline'] === $selection['topology_fingerprints']['candidate'], 'identical topology bytes have different fingerprints');
    ensure(in_array('school:Clubs', $selection['modules'], true), 'task missed untracked reverse consumer');
    pass('task scope includes dirty tracked files and untracked candidate files');
    put($directory.'/untracked-global.txt', 'unknown');
    ensure(select($directory, [$base, '--shadow', '--scope=task'])['shadow']['full'], 'untracked unknown path escaped');
    pass('dirty/untracked unknown path broadens task selection');

    $directory = fixture('immutable-pr');
    put($directory.'/'.$identity, '<?php // committed producer');
    $head = commit($directory);
    $expected = select($directory, [$base, $head, '--shadow'])['shadow'];
    document($directory.'/apps/foreign/service.json', ['id' => 'foreign', 'modules' => []]);
    $foreignHead = commit($directory);
    document($directory.'/modules/ai/AiCore/tests/owner-boundaries.json', ['tests' => []]);
    $actual = select($directory, [$base, $head, '--shadow'])['shadow'];
    ensure($actual === $expected && ! in_array('foreign', $actual['services'], true), 'PR used later HEAD or dirty current topology');
    pass('old committed candidate ignores later HEAD and foreign dirty topology');

    foreach (['malformed', 'symlink'] as $kind) {
        $directory = fixture($kind);
        $path = $directory.'/modules/ai/AiCore/tests/owner-boundaries.json';
        if ($kind === 'malformed') {
            put($path, '{invalid secret should not appear');
        } else {
            unlink($path);
            symlink($directory.'/apps/identity/service.json', $path);
        }
        put($directory.'/'.$identity, '<?php // changed');
        $selection = select($directory, [$base, '--shadow', '--scope=task'])['shadow'];
        ensure($selection['full'] && ! str_contains(json_encode($selection), 'secret should'), 'unsafe topology did not fail closed');
        pass($kind.' topology expands globally without exposing input content');
    }

    foreach (['consumes', 'provides', 'extra', 'edufy', 'null-events', 'missing-consumes', 'missing-events', 'missing-extra', 'missing-edufy', 'missing-depends-on'] as $kind) {
        $directory = fixture('malformed-parent-'.$kind);
        $path = in_array($kind, ['extra', 'edufy', 'missing-extra', 'missing-edufy', 'missing-depends-on'], true) ? 'modules/school/Clubs/composer.json' : 'apps/school/service.json';
        $document = json_decode(file_get_contents($directory.'/'.$path), true);
        if ($kind === 'missing-consumes') {
            unset($document['consumes']);
        } elseif ($kind === 'missing-events') {
            unset($document['consumes']['events']);
        } elseif ($kind === 'missing-extra') {
            unset($document['extra']);
        } elseif ($kind === 'missing-edufy') {
            unset($document['extra']['edufy']);
        } elseif ($kind === 'missing-depends-on') {
            unset($document['extra']['edufy']['depends_on']);
        } elseif ($kind === 'edufy') {
            $document['extra'] = ['edufy' => 'malformed'];
        } elseif ($kind === 'null-events') {
            $document['consumes']['events'] = null;
        } else {
            $document[$kind] = 'malformed';
        }
        document($directory.'/'.$path, $document);
        // Both snapshots are malformed, so baseline union cannot rescue a silently omitted edge.
        $malformedBase = commit($directory);
        put($directory.'/'.$identity, '<?php // implementation fault with malformed topology');
        $selection = select($directory, [$malformedBase, commit($directory), '--shadow'])['shadow'];
        ensure($selection['full'] && str_contains($selection['full_reason'], 'invalid declaration'), 'malformed parent silently erased edges: '.$kind);
        pass('malformed '.$kind.' parent/list in both snapshots expands globally');
    }

    $empty = select($seed, [$base, $base, '--shadow'])['shadow'];
    ensure($empty['services'] === [] && $empty['modules'] === [] && $empty['contours'] === [] && $empty['advisory_only'], 'empty planning result became test evidence');
    pass('empty committed diff is explicitly advisory with no selected contours');
    put($temporary.'/empty.paths', '');
    run($seed, ['php', 'tools/bin/impact', '--files='.$temporary.'/empty.paths', '--shadow'], 2);
    run($seed, ['php', 'tools/bin/impact', $base, '--scope=task'], 64);
    run($seed, ['php', 'tools/bin/impact', '--files='.$temporary.'/empty.paths', '--shadow', '--scope=pr'], 64);
    pass('empty file list and ambiguous scope combinations fail closed');
    $qualified = select($seed, ['--shadow', '--scope=qualification']);
    ensure($qualified['full'] && $qualified['shadow']['full'] && count($qualified['shadow']['services']) === count($owners), 'qualification not global');
    pass('qualification requests all outcomes explicitly');
    file_put_contents($evidence.'/summary.json', json_encode(['passed' => $passed, 'seed_commit' => $base, 'source_sha256' => [
        'impact' => hash_file('sha256', $root.'/tools/bin/impact'), 'impact-shadow.php' => hash_file('sha256', $root.'/tools/bin/lib/impact-shadow.php'),
    ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    echo 'impact-shadow: '.$passed.' checks passed; evidence '.$evidence."\n";
} finally {
    $cleanup = proc_open(['rm', '-rf', $temporary], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (is_resource($cleanup)) {
        proc_close($cleanup);
    }
}
