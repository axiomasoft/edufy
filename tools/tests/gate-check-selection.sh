#!/usr/bin/env bash
# Actual gate/impact CLIs against frozen disposable Git candidates. No vendor, DB or Docker daemon.
# External-command doubles are used ONLY for fail-fast control-flow assertions, never product validation.
# GATE_TEST_EVIDENCE_DIR must be new; optional GATE_TEST_BEFORE freezes an operator's pre-edit gate snapshot.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/edufy-gate-selection.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT
EVIDENCE="${GATE_TEST_EVIDENCE_DIR:-$TMP/evidence}"
mkdir "$EVIDENCE"
php -- "$ROOT" "$TMP" "$EVIDENCE" <<'PHP'
<?php
declare(strict_types=1);
[$script, $root, $tmp, $evidence] = $argv;
$sequence = 0; $count = 0; $measurements = []; $cases = [];
function need(bool $condition, string $message): void {
    if (! $condition) { throw new RuntimeException($message); }
}
function put(string $path, string $body): void {
    if (! is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); }
    file_put_contents($path, $body);
}
function run(array $command, string $cwd, array $env = []): array {
    global $sequence, $evidence;
    $id = sprintf('%04d', ++$sequence); $start = microtime(true);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, array_merge(getenv(), $env));
    need(is_resource($process), 'cannot start command');
    $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process); $finish = microtime(true);
    $result = ['command' => $command, 'cwd' => $cwd, 'environment' => $env, 'exit' => $exit,
        'start' => gmdate('c', (int) $start), 'finish' => gmdate('c', (int) $finish),
        'elapsed_ms' => round(($finish - $start) * 1000, 3), 'log' => $evidence.'/'.$id.'.json',
        'stdout' => $stdout, 'stderr' => $stderr];
    file_put_contents($result['log'], json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    file_put_contents($evidence.'/commands.jsonl', json_encode(array_diff_key($result, array_flip(['stdout', 'stderr'])), JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
    return $result;
}
function checked(array $command, string $cwd): string {
    $r = run($command, $cwd); need($r['exit'] === 0, 'setup failed: '.json_encode($r)); return rtrim($r['stdout'], "\n");
}
function git(string $cwd, array $args): string {
    return checked(['git', '-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false', ...$args], $cwd);
}
function ok(string $name): void { global $count; $count++; echo 'PASS '.$name."\n"; }
function inventory(string $directory): array {
    $map = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($directory) + 1);
        if (! str_starts_with($path, '.git/') && ! str_starts_with($path, 'storage/')) {
            $map[$path] = $file->isLink() ? 'link:'.readlink($file->getPathname()) : hash_file('sha256', $file->getPathname());
        }
    }
    ksort($map); return $map;
}
$snapshot = git($root, ['rev-parse', '--verify', 'HEAD^{commit}']);
$seed = $tmp.'/seed'; mkdir($seed);
$paths = ['tools/bin/gate', 'tools/bin/impact', 'tools/bin/lib/workspace.php', 'tools/bin/lib/test-ledger.php', 'architecture/ledger/test-migration.json'];
foreach (explode("\n", git($root, ['ls-tree', '-r', '--name-only', $snapshot, '--', 'apps', 'modules'])) as $path) {
    if (preg_match('#^(apps/[^/]+/service\.json|modules/[^/]+/[^/]+/composer\.json)$#D', $path)) { $paths[] = $path; }
}
$sourceHashes = [];
foreach ($paths as $path) {
    $r = run(['git', '-C', $root, 'show', $snapshot.':'.$path], $root);
    need($r['exit'] === 0, 'snapshot missing '.$path); put($seed.'/'.$path, $r['stdout']);
    $sourceHashes[$path] = hash('sha256', $r['stdout']);
}
$before = getenv('GATE_TEST_BEFORE');
put($seed.'/tools/bin/gate-before', $before ? file_get_contents($before) : file_get_contents($seed.'/tools/bin/gate'));
put($seed.'/tools/bin/gate', file_get_contents($root.'/tools/bin/gate'));
put($seed.'/tools/bin/impact', file_get_contents($root.'/tools/bin/impact'));
$gateHash = hash_file('sha256', $seed.'/tools/bin/gate');
$impactHash = hash_file('sha256', $seed.'/tools/bin/impact');
put($seed.'/.gitignore', "/storage/\n/tools/vendor/\n");
put($seed.'/contracts/_shared/marker.json', '{"base":"main"}');
put($seed.'/tools/vendor/autoload.php', '<?php // control-flow fixture only');
put($seed.'/tools/vendor/bin/pint', '#!/bin/sh'); chmod($seed.'/tools/vendor/bin/pint', 0755);
git($seed, ['init', '--quiet', '--template=', '-b', 'main']);
git($seed, ['config', 'user.name', 'Gate fixture']); git($seed, ['config', 'user.email', 'gate@example.invalid']);
git($seed, ['add', '.']); git($seed, ['commit', '--quiet', '-m', 'immutable main fixture']);
$main = git($seed, ['rev-parse', 'HEAD']);
git($seed, ['checkout', '--quiet', '-b', 'item-work']);
// Broad prior work is deliberately outside the item baseline, including Composer, tool, schema and contract paths.
put($seed.'/modules/content/ContentStudio/src/Prior.php', '<?php // prior branch work');
put($seed.'/modules/content/ContentStudio/composer.json', file_get_contents($seed.'/modules/content/ContentStudio/composer.json')."\n");
put($seed.'/tools/tests/prior.sh', '# prior tooling');
put($seed.'/modules/content/ContentStudio/database/migrations/prior.php', '<?php // prior schema');
put($seed.'/contracts/_shared/marker.json', '{"base":"item"}');
git($seed, ['add', '.']); git($seed, ['commit', '--quiet', '-m', 'prior completed branch work']);
$item = git($seed, ['rev-parse', 'HEAD']);
// Simulate a pushed ref newer than the item baseline; --only must not consult it.
git($seed, ['config', 'remote.origin.url', $seed]); git($seed, ['config', 'remote.origin.fetch', '+refs/heads/*:refs/remotes/origin/*']);
git($seed, ['config', 'branch.item-work.remote', 'origin']); git($seed, ['config', 'branch.item-work.merge', 'refs/heads/main']);
git($seed, ['config', 'push.default', 'upstream']);
git($seed, ['update-ref', 'refs/remotes/origin/main', $item]);
$all = []; $allModules = [];
foreach (glob($seed.'/apps/*/service.json') as $file) {
    $j = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR); $all[] = $j['id'];
    foreach ($j['modules'] as $module) { $allModules[] = $j['id'].':'.$module; }
}
sort($all); sort($allModules);
function fixture(string $name, ?callable $change = null): string {
    global $seed, $tmp;
    $d = $tmp.'/'.$name; mkdir($d); checked(['cp', '-a', $seed.'/.', $d], $tmp);
    if ($change !== null) { $change($d); } return $d;
}
function gate(string $name, string $d, array $options = [], bool $before = false, int $exit = 0, array $env = []): array {
    global $main, $evidence, $cases;
    $inputs = inventory($d);
    $r = run(['bash', 'tools/bin/gate'.($before ? '-before' : ''), 'main', ...$options], $d, $env);
    need($r['exit'] === $exit, $name.' gate exit: '.json_encode($r));
    preg_match('/run (g\d+)/', $r['stdout'], $match);
    $out = isset($match[1]) ? $d.'/storage/hybrid/gate/'.$match[1] : null;
    $impact = $out !== null && is_file($out.'/impact.json') ? json_decode(file_get_contents($out.'/impact.json'), true, flags: JSON_THROW_ON_ERROR) : null;
    $stages = []; preg_match_all('/^==\s+(\S+)/m', $r['stdout'], $stages);
    $probes = null; if (preg_match('/branch probes \[([^]]*)\]/', $r['stdout'], $m)) { $probes = $m[1] === '' ? [] : explode(' ', $m[1]); }
    $r += ['impact' => $impact, 'stages' => $stages[1], 'branch_probe_services' => $probes,
        'changed_paths' => $out !== null && is_file($out.'/changed.txt') ? file($out.'/changed.txt', FILE_IGNORE_NEW_LINES) : [],
        'fixture_sha256' => hash('sha256', json_encode($inputs)), 'candidate_commit' => git($d, ['rev-parse', 'HEAD']), 'out' => $out];
    need($inputs === inventory($d), $name.' mutated source inputs');
    $cases[$name] = array_diff_key($r, array_flip(['stdout', 'stderr']));
    if ($out !== null) {
        mkdir($evidence.'/'.$name);
        foreach (glob($out.'/*') as $file) { if (is_file($file)) { copy($file, $evidence.'/'.$name.'/'.basename($file)); } }
    }
    return $r;
}
function selection(array $r, array $services, ?array $modules = null, bool $neg = false, bool $db = false): void {
    need($r['impact'] !== null && $r['impact']['services'] === $services, 'wrong services '.$r['log']);
    if ($modules !== null) { need($r['impact']['modules'] === $modules, 'wrong modules '.$r['log']); }
    need(in_array('negatives', $r['stages'], true) === $neg, 'wrong negative decision '.$r['log']);
    need(in_array('db', $r['stages'], true) === $db, 'wrong DB decision '.$r['log']);
}
function pair(string $name, string $d, array $services, ?array $modules, bool $neg = false, bool $db = false): array {
    global $item, $measurements, $all;
    $old = gate($name.'-before', $d, ['--dry-run'], true);
    $new = gate($name.'-after', $d, ['--item-base='.$item, '--dry-run']);
    selection($old, $all, null, true, true); selection($new, $services, $modules, $neg, $db);
    need($old['fixture_sha256'] === $new['fixture_sha256'], 'paired inputs differ');
    $measurements[$name] = ['before' => $old, 'after' => $new];
    printf("MEASURE %s services=%d->%d stages=%d->%d selection_ms=%.3f->%.3f\n", $name, count($old['impact']['services']), count($new['impact']['services']), count($old['stages']), count($new['stages']), $old['elapsed_ms'], $new['elapsed_ms']);
    ok($name); return $new;
}
$docs = fixture('docs', fn ($d) => put($d.'/docs/item.md', 'current item'));
pair('docs-after-broad-branch', $docs, [], []);
$module = fixture('module', fn ($d) => put($d.'/modules/school/Clubs/src/Current.php', '<?php // item code'));
$r = pair('module-code', $module, ['school'], ['school:Clubs']);
need($r['branch_probe_services'] === [], 'prior Composer work triggered probes');
need(array_slice($r['stages'], 0, 7) === ['workspace', 'contracts', 'ledger', 'pint', 'deptrac', 'static-arch', 'locks'], 'cheap checks must precede locks');
ok('cheap stage order without omissions');
$ledger = 'architecture/ledger/test-migration.json';
$native = fixture('native', function ($d) use ($ledger) {
    $j = json_decode(file_get_contents($d.'/'.$ledger), false, flags: JSON_THROW_ON_ERROR);
    $path = 'modules/school/Clubs/tests/Unit/ItemNativeTest.php';
    $j->active->files[] = (object) ['file' => $path, 'status' => 'moved', 'runner_results' => [], 'dependency_scan_exempt' => false, 'original_sha256' => null];
    put($d.'/'.$ledger, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    put($d.'/'.$path, '<?php final class ItemNativeTest extends \\PHPUnit\\Framework\\TestCase { public function testNative(): void { self::assertTrue(true); } }'); git($d, ['add', $ledger]);
});
pair('native-test-additive-ledger', $native, ['school'], ['school:Clubs']);
$composer = fixture('composer', function ($d) {
    $p = $d.'/modules/school/Clubs/composer.json'; put($p, file_get_contents($p)."\n");
    put($d.'/modules/content/ContentStudio/src/Current.php', '<?php // second owner code');
});
$r = pair('local-module-composer', $composer, ['content', 'school'], ['content:ContentStudio', 'school:Clubs']);
need($r['branch_probe_services'] === ['school'], 'local Composer probe did not intersect needed owners'); ok('local Composer: one service/two resolver commands');
$mixed = fixture('mixed', function ($d) {
    $p = $d.'/modules/school/Clubs/composer.json'; put($p, file_get_contents($p)."\n"); put($d.'/tools/tests/current-tool.sh', '# current global tool');
});
$r = pair('module-composer-plus-global-tool', $mixed, $all, $allModules, true);
need($r['branch_probe_services'] === $all, 'global tool must conservatively keep probes'); ok('global tool keeps all lock probes');
$globalComposer = fixture('global-composer', fn ($d) => put($d.'/composer.json', '{}'));
$r = pair('global-composer', $globalComposer, $all, $allModules);
need($r['branch_probe_services'] === $all, 'root Composer must keep all probes');
foreach ([['schema', 'architecture/manifests/data-ownership.json', false, true], ['tool', 'tools/bin/current-tool', true, false],
    ['packages', 'packages/wire/src/Current.php', false, true], ['unknown', 'unknown/current.txt', false, false],
    ['unknown-module', 'modules/noowner/Foo/src/Current.php', false, false], ['global-schema', 'contracts/_shared/current.schema.json', true, false]] as [$name, $path, $neg, $db]) {
    $d = fixture($name, fn ($d) => put($d.'/'.$path, '{}'));
    pair($name, $d, $all, $allModules, $neg, $db);
}
foreach (['modules/school/Unknown/composer.json', 'modules/school/Clubs/composer.lock'] as $i => $path) {
    $d = fixture('unsupported-composer-'.$i, fn ($d) => put($d.'/'.$path, '{}'));
    $r = gate('unsupported-composer-'.$i, $d, ['--item-base='.$item, '--dry-run']);
    need($r['branch_probe_services'] === $r['impact']['services'] && $r['branch_probe_services'] !== [], 'unsupported Composer input narrowed probes');
    ok('unsupported Composer remains conservative '.$i);
}
$badList = run(['php', 'tools/bin/impact', '--files='.$tmp.'/absent-path-list', '--ledger-base='.$item], $module);
need($badList['exit'] === 2 && str_contains($badList['stderr'], 'cannot read --files'), 'unreadable path list failed open'); ok('unreadable impact input fails closed');
foreach (['existing-row', 'invalid-ledger', 'deleted-ledger', 'unreadable-ledger'] as $name) {
    $d = fixture($name, function ($d) use ($name, $ledger) {
        if ($name === 'deleted-ledger' || $name === 'unreadable-ledger') {
            unlink($d.'/'.$ledger); if ($name === 'unreadable-ledger') { symlink('/nonexistent/ledger', $d.'/'.$ledger); }
        } elseif ($name === 'invalid-ledger') { put($d.'/'.$ledger, '{invalid'); }
        else { $j = json_decode(file_get_contents($d.'/'.$ledger)); $j->active->files[0]->status = 'obsolete:requirement'; put($d.'/'.$ledger, json_encode($j)); }
        git($d, ['add', $ledger]);
    });
    $r = gate($name, $d, ['--item-base='.$item, '--dry-run']); selection($r, $all, $allModules); ok('unsafe ledger remains global: '.$name);
}
$combined = fixture('combined', function ($d) {
    put($d.'/modules/school/Clubs/src/Committed.php', '<?php // committed unit'); git($d, ['add', '.']); git($d, ['commit', '--quiet', '-m', 'first item unit']);
    git($d, ['update-ref', 'refs/remotes/origin/main', git($d, ['rev-parse', 'HEAD'])]);
    put($d.'/modules/content/ContentStudio/composer.json', file_get_contents($d.'/modules/content/ContentStudio/composer.json')."\n");
    put($d.'/modules/government/Government/src/Untracked.php', '<?php // untracked unit');
});
$r = gate('committed-dirty-untracked', $combined, ['--item-base='.$item, '--dry-run']);
selection($r, ['content', 'government', 'school'], ['content:ContentStudio', 'government:Government', 'school:Clubs']);
need(count($r['changed_paths']) === 3, 'must include committed+dirty+untracked paths'); ok('all item units since dispatch, dirty and untracked');
$only = fixture('only', function ($d) {
    put($d.'/modules/school/Clubs/database/migrations/current.php', '<?php // current schema');
    put($d.'/modules/school/Clubs/composer.json', file_get_contents($d.'/modules/school/Clubs/composer.json')."\n");
    put($d.'/tools/tests/current-tool.sh', '# current tool'); git($d, ['add', '.']); git($d, ['commit', '--quiet', '-m', 'committed item inputs']);
    git($d, ['update-ref', 'refs/remotes/origin/main', git($d, ['rev-parse', 'HEAD'])]);
});
$r = gate('only-school', $only, ['--item-base='.$item, '--only=school', '--dry-run']);
need(git($only, ['rev-parse', '@{push}']) === git($only, ['rev-parse', 'HEAD']), 'pushed-ref control does not resolve');
need(in_array('isolation-school', $r['stages'], true) && ! in_array('isolation-content', $r['stages'], true), 'only isolation wrong');
need(in_array('negatives', $r['stages'], true) && in_array('db', $r['stages'], true) && $r['branch_probe_services'] === ['school'], 'only incorrectly used pushed ref'); ok('only includes committed negatives/DB/locks against item baseline');
$r = gate('only-content', $only, ['--item-base='.$item, '--only=content', '--dry-run']);
need(in_array('negatives', $r['stages'], true) && ! in_array('db', $r['stages'], true), 'only local DB owner intersection'); ok('only intersects local DB owners while retaining negatives');
$r = gate('only-default-main', $only, ['--only=school', '--dry-run']);
need(in_array('db', $r['stages'], true) && in_array('negatives', $r['stages'], true) && $r['branch_probe_services'] === ['school'], 'default only must use main paths'); ok('default only uses main consistently');
$r = gate('only-global-db', $globalComposer, ['--item-base='.$item, '--only=school', '--dry-run']);
// A separate global schema control must run DB even when --only filters out its apparent owner.
$globalDb = fixture('global-db', fn ($d) => put($d.'/packages/wire/src/Schema.php', '<?php // global DB input'));
$r = gate('only-global-schema', $globalDb, ['--item-base='.$item, '--only=school', '--dry-run']); need(in_array('db', $r['stages'], true), 'global DB was hidden by only'); ok('only cannot hide global DB');
$tree = git($seed, ['rev-parse', 'HEAD^{tree}']);
$unrelated = git($seed, ['commit-tree', $tree, '-m', 'unrelated']); git($docs, ['fetch', '--quiet', $seed, $unrelated]);
$blob = git($docs, ['rev-parse', 'HEAD:'.$ledger]);
foreach (['HEAD', substr($item, 0, 8), '', str_repeat('0', 40), $blob, $unrelated] as $i => $bad) {
    gate('invalid-ref-'.$i, $docs, ['--item-base='.$bad, '--dry-run'], exit: 64); ok('invalid item ref '.$i);
}
gate('missing-item-argument', $docs, ['--item-base', '--dry-run'], exit: 64); ok('missing item argument');
gate('bad-main-ref', $docs, ['--item-base='.$item, '--dry-run', 'bad-ref'], exit: 64); ok('extra/invalid compatibility base refused');
foreach ([['--only=school'], ['--only='], ['--item-base='.$item], ['--item-base=']] as $i => $opts) {
    gate('full-incompatible-'.$i, $docs, ['--full', '--dry-run', ...$opts], exit: 64); ok('full rejects incompatible mode '.$i);
}
$r = gate('full-main', $module, ['--full', '--dry-run']); selection($r, $all, $allModules, true, true);
$old = gate('full-main-before', $module, ['--full', '--dry-run'], true); selection($old, $all, $allModules, true, true);
$a = $r['stages']; $b = $old['stages']; sort($a); sort($b); need($a === $b && count(array_filter($a, fn ($s) => str_starts_with($s, 'suites-'))) === count($all), 'full stages lost or duplicated'); ok('original final main full coverage retained, all service suites/negatives/DB');
$clean = fixture('clean');
foreach ([$clean, $docs] as $i => $d) {
    // main points at the item baseline in this isolated control, removing all prior branch work.
    git($d, ['update-ref', 'refs/heads/main', $item]);
    $r = gate('full-empty-docs-'.$i, $d, ['--full', '--dry-run']); selection($r, $all, $allModules, true, true); ok('full cannot take empty/docs shortcut '.$i);
}
// Controlled external commands: real gate CLI/functions and real Git/impact; no checks are stubbed in production.
$bin = $tmp.'/bin'; mkdir($bin); $realPhp = PHP_BINARY;
put($bin.'/php', '#!/bin/sh'."\n".'case "$1" in tools/bin/doctor|tools/bin/workspace) exit 0 ;; esac'."\n".'exec '.escapeshellarg($realPhp).' "$@"'."\n");
put($bin.'/bash', <<<'SH'
#!/bin/sh
if [ "$1" = tools/tests/lock-branch-independence.sh ]; then
  printf 'probe %s\n' "$2" >> "$CONTROL_LOG"
  exit 0
fi
exec /bin/bash "$@"
SH);
put($bin.'/docker', '#!'.$realPhp."\n". <<<'DOUBLE'
<?php
$a = array_slice($argv, 1);
file_put_contents(getenv('CONTROL_LOG'), json_encode($a)."\n", FILE_APPEND);
if (($a[0] ?? '') === 'inspect') { echo "true\n"; exit(0); }
if (($a[0] ?? '') !== 'exec') { exit(0); }
$line = implode(' ', $a); $step = getenv('CONTROL_FAIL');
if (($step === 'contracts' && str_contains($line, 'tools/bin/contracts check'))
    || ($step === 'ledger' && str_contains($line, 'tools/bin/test ledger'))
    || ($step === 'pint' && str_contains($line, 'tools/vendor/bin/pint'))
    || ($step === 'deptrac' && str_contains($line, 'deptrac analyse'))
    || ($step === 'static-arch' && str_contains($line, 'static-arch/run.php'))) { exit(42); }
// End the successful cheap-prefix control at locks; no app installs or later suites run with doubles.
if ($step === 'locks' && str_contains($line, ' validate ')) { exit(43); }
DOUBLE);
foreach (['php', 'bash', 'docker'] as $name) { chmod($bin.'/'.$name, 0755); }
$control = fixture('control', function ($d) {
    put($d.'/modules/school/Clubs/src/Current.php', '<?php // cheap PHP check');
    put($d.'/modules/school/Clubs/composer.json', file_get_contents($d.'/modules/school/Clubs/composer.json')."\n");
});
$controlOrders = [];
foreach (['contracts', 'ledger', 'pint', 'deptrac', 'static-arch', 'locks'] as $failure) {
    $log = $evidence.'/control-'.$failure.'.log';
    $env = ['PATH' => $bin.':'.getenv('PATH'), 'CONTROL_LOG' => $log, 'CONTROL_FAIL' => $failure, 'GATE_MIN_MEM_MB' => '0'];
    $r = gate('fail-fast-'.$failure, $control, ['--item-base='.$item], exit: 1, env: $env);
    $commands = file_get_contents($log);
    if ($failure !== 'locks') { need(! str_contains($commands, 'probe '), 'cheap failure reached expensive branch probes'); }
    need(str_contains($r['stdout'], 'FAILED at '.$failure), 'wrong controlled failure');
    if ($failure !== 'locks') { need(! in_array('locks', $r['stages'], true), 'locks executed before cheap failure'); }
    if ($failure !== 'contracts') { need(file_get_contents($r['out'].'/contracts-base/_shared/marker.json') === '{"base":"main"}', 'contracts compatibility used item baseline'); }
    $controlOrders[$failure] = $r['stages']; ok('control-flow failure '.$failure.' before costly probes');
}
$env = ['PATH' => $bin.':'.getenv('PATH'), 'CONTROL_LOG' => $evidence.'/control-before.log', 'CONTROL_FAIL' => 'pint', 'GATE_MIN_MEM_MB' => '0'];
$old = gate('fail-fast-before', $control, [], true, 1, $env);
if ($before) {
    need(in_array('locks', $old['stages'], true) && array_search('locks', $old['stages'], true) < array_search('pint', $old['stages'], true)
        && str_contains(file_get_contents($env['CONTROL_LOG']), 'probe '), 'original expensive-before-cheap order not observed');
}
need(in_array('pint', $old['stages'], true), 'snapshot control did not reach its Pint failure');
ok('actual snapshot default command order recorded');
// Each standalone regression is registered once per gate and once in CI; no nested invocation of either.
foreach (['tools/tests/gate-check-selection.sh', 'tools/tests/impact-native-ledger.sh', 'tools/tests/gate-vendor-freshness.sh'] as $test) {
    need(substr_count(file_get_contents($root.'/tools/bin/gate'), $test) === 1, 'gate registration count '.$test);
    need(substr_count(file_get_contents($root.'/.github/workflows/tests.yml'), $test) === 1, 'CI registration count '.$test);
}
ok('standalone regression wiring exactly once, U3 freshness registration retained');
need(hash_file('sha256', $root.'/tools/bin/gate') === $gateHash && hash_file('sha256', $root.'/tools/bin/impact') === $impactHash, 'candidate drift');
file_put_contents($evidence.'/measurements.json', json_encode(['scope' => 'Actual gate dry-run selection/setup/discovery only, one paired sample per identical fixture; planned stages/probes are not executed tests or speed estimates.', 'cases' => $measurements], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
file_put_contents($evidence.'/fixtures.json', json_encode(['source_commit' => $snapshot, 'source_files_sha256' => $sourceHashes,
    'gate_sha256' => $gateHash, 'impact_sha256' => $impactHash, 'before_gate_sha256' => hash_file('sha256', $seed.'/tools/bin/gate-before'),
    'main_commit' => $main, 'item_commit' => $item, 'seed_files' => inventory($seed), 'cases' => $cases,
    'control_orders' => $controlOrders, 'original_control_order' => $old['stages']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
printf("gate-check-selection: %d assertions PASS; source=%s candidate=%s evidence=%s\n", $count, $snapshot, $gateHash, $evidence);
PHP
