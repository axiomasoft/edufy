#!/usr/bin/env bash
# Real impact CLI regressions; no vendor, Docker, database or mutable workspace manifests.
# The candidate is copied once. All other inputs come from this immutable source commit.
# IMPACT_TEST_EVIDENCE_DIR may name a NEW directory in which to retain raw receipts/measurements.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/edufy-impact-native.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT
EVIDENCE="${IMPACT_TEST_EVIDENCE_DIR:-$TMP/evidence}"
mkdir "$EVIDENCE"
php -- "$ROOT" "$TMP" "$EVIDENCE" <<'PHP'
<?php
declare(strict_types=1);

[$script, $root, $tmp, $evidence] = $argv;
$snapshot = trim(shell_exec('git -C '.escapeshellarg($root).' rev-parse --verify HEAD^{commit}') ?? '');
if (preg_match('/^[a-f0-9]{40}$/D', $snapshot) !== 1) { throw new RuntimeException('cannot freeze HEAD snapshot'); }
$ledger = 'architecture/ledger/test-migration.json';
$native = 'modules/school/Clubs/tests/Unit/NativeImpactTest.php';
$content = 'modules/content/ContentStudio/tests/Unit/NativeImpactTest.php';
$seed = $tmp.'/seed';
$count = 0;
$sequence = 0;
$measurements = [];
$fixtures = [];
function ensure(bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
function put(string $path, string $body): void {
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $body);
}
function run(array $command, string $cwd, string $stdin = ''): array {
    global $sequence, $evidence;
    $id = sprintf('%04d', ++$sequence);
    $start = microtime(true);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    ensure(is_resource($process), 'cannot start CLI');
    if ($stdin !== '') { fwrite($pipes[0], $stdin); }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    $finish = microtime(true);
    $record = ['command' => $command, 'cwd' => $cwd, 'exit' => $exit,
        'start' => gmdate('c', (int) $start), 'finish' => gmdate('c', (int) $finish),
        'elapsed_ms' => round(($finish - $start) * 1000, 3), 'log' => $evidence.'/'.$id.'.json'];
    file_put_contents($record['log'], json_encode($record + ['stdin' => $stdin, 'stdout' => $stdout, 'stderr' => $stderr], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    file_put_contents($evidence.'/commands.jsonl', json_encode($record, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
    return $record + ['stdout' => $stdout, 'stderr' => $stderr];
}
function checked(array $command, string $cwd): string {
    $result = run($command, $cwd);
    ensure($result['exit'] === 0, 'setup failed: '.json_encode($result));
    return rtrim($result['stdout'], "\n");
}
function git(string $cwd, array $args): string {
    return checked(['git', '-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false', ...$args], $cwd);
}
function inventory(string $directory): array {
    $result = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $path = substr($file->getPathname(), strlen($directory) + 1);
        if (str_starts_with($path, '.git/')) {
            continue;
        }
        $result[$path] = $file->isLink() ? 'link:'.readlink($file->getPathname()) : hash_file('sha256', $file->getPathname());
    }
    ksort($result);
    return $result;
}
/** Mutable fixture maps, preserving empty JSON objects in the immutable snapshot. */
function fixtureValue(mixed $value): mixed {
    if ($value instanceof stdClass) {
        $properties = get_object_vars($value);
        if ($properties === []) { return $value; }
        $value = $properties;
    }
    return is_array($value) ? array_map('fixtureValue', $value) : $value;
}
function saveLedger(string $directory, array $document): void {
    global $ledger;
    put($directory.'/'.$ledger, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}
function addNative(string $directory, array &$document, string $path): void {
    $document['active']['files'][] = ['file' => $path, 'status' => 'moved', 'runner_results' => [],
        'dependency_scan_exempt' => false, 'original_sha256' => null];
    put($directory.'/'.$path, "<?php\ndeclare(strict_types=1);\nuse PHPUnit\\Framework\\TestCase;\nfinal class NativeImpactTest extends TestCase { public function testNative(): void { self::assertTrue(true); } }\n");
}

// Copy only named, immutable inputs. Never read current apps/, modules/ or architecture/.
mkdir($seed);
$paths = ['tools/bin/impact', 'tools/bin/lib/workspace.php', 'tools/bin/lib/test-ledger.php', $ledger];
foreach (explode("\n", git($root, ['ls-tree', '-r', '--name-only', $snapshot, '--', 'apps', 'modules'])) as $path) {
    if (preg_match('#^(apps/[^/]+/service\.json|modules/[^/]+/[^/]+/composer\.json)$#D', $path)) {
        $paths[] = $path;
    }
}
$sourceHashes = [];
foreach ($paths as $path) {
    // Preserve bytes, including the terminating newline from git show.
    $result = run(['git', '-C', $root, 'show', $snapshot.':'.$path], $root);
    ensure($result['exit'] === 0, 'immutable snapshot unavailable: '.$path);
    put($seed.'/'.$path, $result['stdout']);
    $sourceHashes[$path] = hash('sha256', $result['stdout']);
}
rename($seed.'/tools/bin/impact', $seed.'/tools/bin/impact-before');
put($seed.'/tools/bin/impact', file_get_contents($root.'/tools/bin/impact'));
foreach (['tools/bin/lib/impact-shadow.php', 'tools/bin/lib/ast-facts.php'] as $path) {
    put($seed.'/'.$path, file_get_contents($root.'/'.$path));
}
$candidateHash = hash_file('sha256', $seed.'/tools/bin/impact');
$original = fixtureValue(json_decode(file_get_contents($seed.'/'.$ledger), false, 512, JSON_THROW_ON_ERROR));
// One synthetic baseline file without a disposition proves that "new row" is not "new test".
put($seed.'/modules/school/Clubs/tests/Unit/AlreadyPresentTest.php', "<?php // present in fixture baseline\n");
git($seed, ['init', '--quiet', '--template=']);
git($seed, ['config', 'user.name', 'Impact fixture']);
git($seed, ['config', 'user.email', 'impact@example.invalid']);
git($seed, ['add', '.']);
git($seed, ['commit', '--quiet', '-m', 'immutable impact fixture seed']);
$baseline = git($seed, ['rev-parse', 'HEAD']);
$seedTree = git($seed, ['rev-parse', 'HEAD^{tree}']);
$seedInventory = inventory($seed);
$allServices = []; $allModules = [];
foreach (glob($seed.'/apps/*/service.json') as $file) {
    $manifest = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $allServices[] = $manifest['id'];
    foreach ($manifest['modules'] as $module) {
        $allModules[] = $manifest['id'].':'.$module;
    }
}
sort($allServices); sort($allModules);

function fixture(string $name, ?callable $change = null): array {
    global $tmp, $seed, $original, $native, $ledger;
    $directory = $tmp.'/'.$name;
    mkdir($directory);
    checked(['cp', '-a', $seed.'/.', $directory], $tmp);
    $document = $original;
    addNative($directory, $document, $native);
    $paths = [$ledger, $native];
    if ($change !== null) {
        $change($directory, $document, $paths);
    }
    saveLedger($directory, $document);
    return [$name, $directory, $paths];
}
function cli(array $fixture, array $options, bool $before = false): array {
    [$name, $directory, $paths] = $fixture;
    global $evidence;
    $list = $evidence.'/'.$name.'.paths';
    file_put_contents($list, implode("\n", $paths)."\n");
    return run(['php', 'tools/bin/impact'.($before ? '-before' : ''), '--files='.$list, ...$options], $directory);
}
function verify(array $fixture, ?array $modules, array $options = [], int $exit = 0, bool $measure = false): void {
    global $baseline, $allServices, $allModules, $count, $fixtures, $measurements, $ledger;
    [$name, $directory] = $fixture;
    $beforeInventory = inventory($directory);
    $result = cli($fixture, $options ?: ['--ledger-base='.$baseline]);
    ensure($result['exit'] === $exit, $name.' exit: '.json_encode($result));
    $summary = $exit === 0 ? json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR) : null;
    if ($summary !== null) {
        $expectedModules = $modules ?? $allModules;
        sort($expectedModules);
        $expectedServices = $modules === null ? $allServices : array_values(array_unique(array_map(static fn ($m) => explode(':', $m)[0], $modules)));
        sort($expectedServices);
        ensure($summary['full'] === ($modules === null) && $summary['services'] === $expectedServices && $summary['modules'] === $expectedModules,
            $name.' selection: '.json_encode($summary));
        $shared = array_values(array_filter($fixture[2], static fn (string $path): bool => str_starts_with($path, 'contracts/_shared/')));
        ensure($summary['narrowed_operations'] === [] && $summary['fallbacks'] === array_map(
            static fn (string $path): string => 'contract-fallback-shared-path:'.$path, $shared
        ), $name.' diagnostic fields');
        if ($modules === null && in_array($ledger, $fixture[2], true) && ! str_starts_with($name, 'global-')) {
            ensure(in_array($ledger, $summary['global_paths'], true), $name.' unsafe ledger was narrowed');
        }
    }
    if ($measure) {
        $old = cli($fixture, [], true);
        $default = cli($fixture, []);
        ensure($old['exit'] === 0 && $default['exit'] === 0, $name.' default CLI failed');
        $oldSummary = json_decode($old['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $currentSummary = json_decode($default['stdout'], true, 512, JSON_THROW_ON_ERROR);
        foreach (['image_services', 'narrowed_operations', 'fallbacks'] as $field) {
            unset($oldSummary[$field], $currentSummary[$field]);
        }
        ensure($oldSummary === $currentSummary, $name.' default suite selection changed');
        $measurements[$name] = ['fixture_sha256' => hash('sha256', json_encode($beforeInventory)),
            'before' => array_intersect_key($old, array_flip(['command', 'cwd', 'exit', 'elapsed_ms', 'start', 'finish', 'log']))
                + array_intersect_key($oldSummary, array_flip(['services', 'modules', 'full'])),
            'after' => array_intersect_key($result, array_flip(['command', 'cwd', 'exit', 'elapsed_ms', 'start', 'finish', 'log']))
                + array_intersect_key($summary, array_flip(['services', 'modules', 'full']))];
        printf("MEASURE %s before=%dservices/%dmodules %.3fms after=%dservices/%dmodules %.3fms\n", $name,
            count($oldSummary['services']), count($oldSummary['modules']), $old['elapsed_ms'],
            count($summary['services']), count($summary['modules']), $result['elapsed_ms']);
    }
    ensure(inventory($directory) === $beforeInventory, $name.' CLI mutated fixture input');
    $fixtures[$name] = ['sha256' => hash('sha256', json_encode($beforeInventory)), 'files' => $beforeInventory,
        'candidate_commit' => git($directory, ['rev-parse', 'HEAD']), 'baseline_commit' => $baseline];
    printf("PASS %s (exit %d)\n", $name, $exit);
    $count++;
}

$safe = fixture('additive-untracked');
verify($safe, ['school:Clubs'], measure: true);
$stdin = run(['php', 'tools/bin/impact', '--files=-', '--ledger-base='.$baseline], $safe[1], $ledger."\n".$native."\n");
ensure($stdin['exit'] === 0 && json_decode($stdin['stdout'], true)['modules'] === ['school:Clubs'], 'stdin change list');
echo "PASS stdin change list\n"; $count++;
verify(fixture('two-owners', function ($d, &$j, &$p) use ($content) { addNative($d, $j, $content); $p[] = $content; }), ['content:ContentStudio', 'school:Clubs'], measure: true);
verify(fixture('two-modules', function ($d, &$j, &$p) { $f = 'modules/school/Journal/tests/Unit/NativeImpactTest.php'; addNative($d, $j, $f); $p[] = $f; }), ['school:Clubs', 'school:Journal']);
$staged = fixture('additive-staged'); git($staged[1], ['add', $ledger, $native]); verify($staged, ['school:Clubs']);
$committed = fixture('additive-committed'); git($committed[1], ['add', $ledger, $native]); git($committed[1], ['commit', '--quiet', '-m', 'native test']);
verify($committed, ['school:Clubs']);
// Committed diff mode must use the requested head, even with an unsafe dirty worktree or a later HEAD.
$head = git($committed[1], ['rev-parse', 'HEAD']);
put($committed[1].'/'.$ledger, '{invalid'); unlink($committed[1].'/'.$native);
$diff = run(['php', 'tools/bin/impact', $baseline, $head, '--ledger-base='.$baseline], $committed[1]);
$j = json_decode($diff['stdout'], true, 512, JSON_THROW_ON_ERROR);
ensure($diff['exit'] === 0 && $j['full'] === false && $j['modules'] === ['school:Clubs'], 'committed candidate read dirty worktree');
git($committed[1], ['add', '-A']); git($committed[1], ['commit', '--quiet', '-m', 'later unsafe candidate']);
$diff = run(['php', 'tools/bin/impact', $baseline, $head, '--ledger-base='.$baseline], $committed[1]);
$j = json_decode($diff['stdout'], true, 512, JSON_THROW_ON_ERROR);
ensure($diff['exit'] === 0 && $j['full'] === false && $j['modules'] === ['school:Clubs'], 'committed candidate read later HEAD');
echo "PASS immutable committed-head selection with dirty worktree and later HEAD\n"; $count++;

$unsafe = [
    'existing-entry' => static function ($d, &$j, &$p) { $j['active']['files'][0]['original_sha256'] = str_repeat('a', 64); },
    'existing-status' => static function ($d, &$j, &$p) { $j['active']['files'][0]['status'] = 'obsolete:requirement'; },
    'existing-row-deleted' => static function ($d, &$j, &$p) { array_shift($j['active']['files']); },
    'existing-row-reordered' => static function ($d, &$j, &$p) { [$j['active']['files'][0], $j['active']['files'][1]] = [$j['active']['files'][1], $j['active']['files'][0]]; },
    'existing-json-container-kind' => static function ($d, &$j, &$p) { $j['active']['files'][count($j['active']['files']) - 2]['runner_results'] = (object) []; },
    'policy-json-container-kind' => static function ($d, &$j, &$p) { $j['active']['dependency_scan_exempt_files'] = (object) []; },
    'obligation' => static function ($d, &$j, &$p) { $j['active']['obligations']['school.owner-boundary-acceptance']['deferral_allowed'] = true; },
    'obligation-deleted' => static function ($d, &$j, &$p) { unset($j['active']['obligations']); },
    'policy' => static function ($d, &$j, &$p) { $j['statuses'][] = 'waived'; },
    'history' => static function ($d, &$j, &$p) { $j['moved'][0]['verified'] = true; },
    'summary' => static function ($d, &$j, &$p) { $j['summary']['moved']++; },
    'unknown-section' => static function ($d, &$j, &$p) { $j['new_policy'] = []; },
    'schema' => static function ($d, &$j, &$p) { $j['schema_version'] = 3; },
    'schema-deleted' => static function ($d, &$j, &$p) { unset($j['schema_version']); },
    'active-schema' => static function ($d, &$j, &$p) { $j['active']['schema_version'] = 2; },
    'active-deleted' => static function ($d, &$j, &$p) { unset($j['active']); },
    'new-exemption' => static function ($d, &$j, &$p) { $i = array_key_last($j['active']['files']); $j['active']['files'][$i]['dependency_scan_exempt'] = true; $j['active']['dependency_scan_exempt_files'][] = $j['active']['files'][$i]['file']; },
    'existing-exemption' => static function ($d, &$j, &$p) { $j['active']['files'][0]['dependency_scan_exempt'] = true; $j['active']['dependency_scan_exempt_files'][] = $j['active']['files'][0]['file']; },
    'missing-test' => static function ($d, &$j, &$p) use ($native) { unlink($d.'/'.$native); },
    'missing-changed-test' => static function ($d, &$j, &$p) { array_pop($p); },
    'duplicate-row' => static function ($d, &$j, &$p) { $j['active']['files'][] = end($j['active']['files']); },
    'non-native-original' => static function ($d, &$j, &$p) { $j['active']['files'][array_key_last($j['active']['files'])]['original_sha256'] = str_repeat('a', 64); },
    'unsupported-row-field' => static function ($d, &$j, &$p) { $j['active']['files'][array_key_last($j['active']['files'])]['service'] = 'content'; },
    'symlink-test' => static function ($d, &$j, &$p) use ($native) { unlink($d.'/'.$native); symlink($d.'/tools/bin/impact', $d.'/'.$native); },
    'symlink-parent' => static function ($d, &$j, &$p) use ($native) { rename($d.'/modules/school/Clubs/tests/Unit', $d.'/outside-tests'); symlink($d.'/outside-tests', $d.'/modules/school/Clubs/tests/Unit'); },
];
foreach (['passed', 'removed', 'pending:school.owner-boundary-acceptance', 'obsolete:requirement', 'replaced_by:test'] as $status) {
    $unsafe['new-status-'.strtok($status, ':')] = static function ($d, &$j, &$p) use ($status) { $j['active']['files'][array_key_last($j['active']['files'])]['status'] = $status; };
}
foreach ($unsafe as $name => $change) {
    verify(fixture($name, $change), null, measure: in_array($name, ['existing-entry', 'existing-status', 'obligation', 'schema'], true));
}
foreach (['modules/school/ContentStudio/tests/Unit/ForeignTest.php', 'modules/nosuchservice/Foo/tests/Unit/UnknownTest.php',
    'apps/school/tests/Unit/OutsideTest.php', 'modules/school/Clubs/tests/../OutsideTest.php',
    'modules/school/Clubs/tests//Unit/DoubleTest.php', 'modules/school/Clubs/tests/Unit/support.php',
    'modules/school/Clubs/tests/Unit/AlreadyPresentTest.php', '/outside/AbsoluteTest.php'] as $i => $path) {
    verify(fixture('invalid-path-'.$i, static function ($d, &$j, &$p) use ($path) {
        $j['active']['files'][array_key_last($j['active']['files'])]['file'] = $path;
        if (! str_starts_with($path, '/') && ! str_contains($path, '..')) { put($d.'/'.$path, '<?php // fixture'); }
        $p[] = $path;
    }), null);
}
foreach (['packages/wire/src/WireException.php', 'architecture/generated/dependencies.json', 'architecture/manifests/data-ownership.json',
    'architecture/grants.json', 'contracts/_shared/schema.json', 'docker/compose.tools.yaml', '.github/workflows/tests.yml',
    'composer.json', 'some/new/top-level/file.txt'] as $i => $path) {
    verify(fixture('global-'.$i, static function ($d, &$j, &$p) use ($path) { $p[] = $path; }), null, measure: in_array($i, [0, 8], true));
}
foreach (['missing-ledger', 'invalid-json', 'symlink-ledger'] as $name) {
    $f = fixture($name);
    if ($name === 'invalid-json') { put($f[1].'/'.$ledger, '{invalid'); }
    else { unlink($f[1].'/'.$ledger); if ($name === 'symlink-ledger') { symlink($seed.'/'.$ledger, $f[1].'/'.$ledger); } }
    verify($f, null);
}
foreach (['HEAD', substr($baseline, 0, 8), '', str_repeat('0', 40)] as $i => $bad) {
    verify($safe, null, ['--ledger-base='.$bad], 2);
}
verify($safe, null, ['--ledger-base'], 2);
$blob = git($seed, ['rev-parse', 'HEAD:'.$ledger]); verify($safe, null, ['--ledger-base='.$blob], 2);
$unrelated = git($seed, ['commit-tree', $seedTree, '-m', 'unrelated history']);
// Import only this fixture's generated object; do not alter the parent repository or seed history.
git($safe[1], ['fetch', '--quiet', $seed, $unrelated]); verify($safe, null, ['--ledger-base='.$unrelated], 2);
$missing = fixture('baseline-without-ledger'); unlink($missing[1].'/'.$ledger); git($missing[1], ['add', $ledger]); git($missing[1], ['commit', '--quiet', '-m', 'baseline has no ledger']);
$missingBase = git($missing[1], ['rev-parse', 'HEAD']); $missingDocument = $original; addNative($missing[1], $missingDocument, $native); saveLedger($missing[1], $missingDocument);
verify($missing, null, ['--ledger-base='.$missingBase]);

// Retain the original B3 assertions, comparing snapshot default CLI and candidate CLI in isolation.
foreach ([['some/new/top-level/file.txt', null], ['modules/nosuchservice/Foo/src/X.php', null],
    ['packages/wire/src/WireException.php', null], ['docs/development/testing/suites.md', []],
    ['"docs/fixtures/\\342\\204\\226-impact.md"', []], ['modules/school/SchoolOrg/src/Example.php', ['school:SchoolOrg']]] as $i => [$path, $selection]) {
    $f = ['default-'.$i, $safe[1], [$path]];
    verify($f, $selection, ['--out='.$evidence.'/default-'.$i.'.json'], measure: true);
}
$empty = ['empty-change', $safe[1], []]; verify($empty, null, ['--out='.$evidence.'/empty.json'], 2);
foreach ([
    ['docs/development/testing/suites.md', ['identity']],
    ['docs/.vitepress/wire-catalog.mjs', ['identity']],
    ['docs/package-lock.json', ['identity']],
    ['scripts/build-private-documentation.mjs', ['identity']],
    ['apps/content/service.json', ['content', 'identity']],
    ['plans/historical.md', []],
    ['contracts/README.md', []],
    ['apps/content/artisan', ['content']],
] as $i => [$path, $images]) {
    $result = cli(['image-'.$i, $safe[1], [$path]], []);
    ensure($result['exit'] === 0 && json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR)['image_services'] === $images,
        'release image selection for '.$path);
}
foreach (['contracts/content/http/v1/operations.json', 'contracts/content/events/item_published/v2.schema.json'] as $i => $path) {
    $result = cli(['image-catalog-'.$i, $safe[1], [$path]], []);
    $summary = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
    $expected = array_unique([...$summary['services'], 'identity']);
    sort($expected);
    ensure($result['exit'] === 0 && $summary['image_services'] === $expected, 'catalog image selection for '.$path);
    $reason = $i === 0 ? 'contract-fallback-no-base-diff:content' : 'contract-fallback-unsupported-path:'.$path;
    ensure($summary['narrowed_operations'] === [] && $summary['fallbacks'] === [$reason], 'catalog fallback for '.$path);
}
$badRef = run(['php', 'tools/bin/impact', str_repeat('0', 40)], $safe[1]);
ensure($badRef['exit'] === 2 && preg_match('/impact: (ref .* is not a commit|git is not available)/', $badRef['stderr']) === 1, 'original unresolved-base assertion');
$count++; echo "PASS original unresolved-base assertion\n";
ensure(inventory($seed) === $seedInventory, 'seed files changed');
ensure(hash_file('sha256', $root.'/tools/bin/impact') === $candidateHash, 'candidate changed during CLI checks');
file_put_contents($evidence.'/measurements.json', json_encode(['note' => 'Single actual CLI sample per engine on identical frozen inputs; elapsed time includes process/git overhead, not suite time.', 'cases' => $measurements], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
file_put_contents($evidence.'/fixtures.json', json_encode(['source_commit' => $snapshot, 'source_files_sha256' => $sourceHashes,
    'candidate_impact_sha256' => $candidateHash, 'test_script_sha256' => hash_file('sha256', $root.'/tools/tests/impact-native-ledger.sh'),
    'fixture_baseline_commit' => $baseline, 'fixture_baseline_tree' => $seedTree,
    'seed_sha256' => hash('sha256', json_encode($seedInventory)), 'cases' => $fixtures], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
printf("impact-native-ledger: %d real CLI cases PASS; source=%s candidate=%s evidence=%s\n", $count, $snapshot, $candidateHash, $evidence);
PHP
