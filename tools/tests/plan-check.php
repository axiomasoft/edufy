<?php

declare(strict_types=1);

const REPO_ROOT = __DIR__ . '/../..';
const PLAN = '/plan/core-ench/';
const CLI = REPO_ROOT . '/tools/bin/plan-check';

function expectPlanCheck(string $case, int $expected, array $arguments, string $diagnostic = ''): void
{
    $process = proc_open(
        [PHP_BINARY, '-n', CLI, ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
    );
    if (! is_resource($process)) {
        throw new RuntimeException("Cannot launch plan-check for {$case}");
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    if ($exit !== $expected || ! str_contains($output, $diagnostic)) {
        throw new RuntimeException("{$case}: expected exit {$expected} and '{$diagnostic}', got {$exit}\n{$output}");
    }
    echo "PASS {$case}\n";
}

function writeFixture(string $file, string $contents): void
{
    if (file_put_contents($file, $contents) === false) {
        throw new RuntimeException("Cannot write fixture {$file}");
    }
}

function changeFixture(string $file, callable $change, callable $check): void
{
    $original = file_get_contents($file);
    writeFixture($file, $change($original));
    try {
        $check();
    } finally {
        writeFixture($file, $original);
    }
}

function changeJsonFixture(string $file, callable $change, callable $check): void
{
    changeFixture($file, static function (string $original) use ($change): string {
        $data = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        $change($data);

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }, $check);
}

function copyPlanFixture(string $root): void
{
    $source = REPO_ROOT . PLAN;
    $files = [
        $source . 'execution.json',
        $source . 'write-scopes.json',
        $source . 'EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md',
        $source . 'inventory/generated-files.json',
        ...glob($source . 'tasks/*.md'),
        ...glob($source . 'specs/*.md'),
    ];
    foreach ($files as $file) {
        $target = $root . PLAN . substr($file, strlen($source));
        if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0700, true)) {
            throw new RuntimeException("Cannot create fixture directory for {$target}");
        }
        if (! copy($file, $target)) {
            throw new RuntimeException("Cannot copy {$file}");
        }
    }
}

function cleanupPlanFixture(string $root): void
{
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        $path = $file->getPathname();
        $removed = $file->isDir() && ! $file->isLink() ? rmdir($path) : unlink($path);
        if (! $removed) {
            throw new RuntimeException("Cannot remove fixture path {$path}");
        }
    }
    if (! rmdir($root)) {
        throw new RuntimeException("Cannot remove fixture directory {$root}");
    }
}

function runFixtureGit(string $root, array $arguments): string
{
    $process = proc_open(
        ['git', '-C', $root, ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
    );
    if (! is_resource($process)) {
        throw new RuntimeException("Cannot launch git {$arguments[0]} for fixture");
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $output === false) {
        throw new RuntimeException("Fixture git {$arguments[0]} failed\n{$output}");
    }

    return trim($output);
}

function testGitDiffFixture(string $root): void
{
    $gitRoot = $root . '/git';
    runFixtureGit(REPO_ROOT, ['clone', '--quiet', '--shared', '--no-checkout', '.', $gitRoot]);
    runFixtureGit($gitRoot, [
        'sparse-checkout', 'set', '--no-cone', PLAN . 'execution.json', PLAN . 'write-scopes.json',
        PLAN . 'inventory/generated-files.json',
    ]);
    runFixtureGit($gitRoot, ['checkout', '--quiet', '--detach', 'HEAD']);
    $base = runFixtureGit($gitRoot, ['rev-parse', 'HEAD']);
    $plan = $gitRoot . PLAN;
    $path = 'scope-expansion-fixture.php';
    $diff = ['--verify-diff', 'T01', "--root={$gitRoot}"];
    expectPlanCheck('N6 Git baseline diff', 0, [...$diff, "--base={$base}"]);

    writeFixture($gitRoot . '/' . $path, '<?php');
    changeJsonFixture($plan . 'write-scopes.json', static function (array &$data) use ($path): void {
        $data['scopes']['T01']['create'][] = $path;
    }, static function () use ($diff, $base, $path): void {
        expectPlanCheck('N6 modified matrix cannot expand Git baseline scope', 1, [...$diff, "--base={$base}"], " - {$path}");
        expectPlanCheck('N6 modified matrix cannot expand default HEAD scope', 1, $diff, " - {$path}");
    });
    changeJsonFixture($plan . 'inventory/generated-files.json', static function (array &$data) use ($path): void {
        $data['files'][0] = $path;
    }, static fn () => expectPlanCheck('N6 modified GEN inventory cannot expand Git baseline scope', 1, [
        '--verify-diff', 'T08', "--root={$gitRoot}", "--base={$base}",
    ], " - {$path}"));
}

function testPlanFixtures(string $root): void
{
    $plan = $root . PLAN;
    $all = ['--all', "--root={$root}"];
    expectPlanCheck('isolated baseline fixture', 0, $all, '46 tasks, 14 waves, 122 GEN paths');

    changeJsonFixture($plan . 'write-scopes.json', static function (array &$data): void {
        $data['scopes']['T02']['modify'][] = './foo/bar.php';
        $data['scopes']['T03']['create'][] = 'foo//bar.php';
    }, static fn () => expectPlanCheck('N1 normalized scope collision', 1, $all, 'T02 / T03 on foo/bar.php'));
    changeJsonFixture($plan . 'write-scopes.json', static function (array &$data): void {
        $data['scopes']['T02']['modify'][] = './foo/bar.php';
        $data['scopes']['T03']['create'][] = 'foo\\bar.php';
    }, static fn () => expectPlanCheck('N1 backslash scope collision', 1, $all, 'T02 / T03 on foo/bar.php'));

    changeJsonFixture($plan . 'execution.json', static function (array &$data): void {
        $data['tasks'][1]['depends_on'][] = 'T03';
    }, static fn () => expectPlanCheck('N2 same-wave dependency', 1, $all, 'not in an earlier wave'));
    changeJsonFixture($plan . 'execution.json', static function (array &$data): void {
        $data['tasks'][0]['depends_on'][] = 'T03';
    }, static fn () => expectPlanCheck('N2 dependency cycle', 1, $all, 'Dependency cycle'));

    foreach (['AGENTS.md', 'architecture/generated/ast-facts/school.json'] as $generated) {
        changeJsonFixture($plan . 'write-scopes.json', static function (array &$data) use ($generated): void {
            $data['scopes']['T03']['modify'][] = $generated;
        }, static fn () => expectPlanCheck("N3 source claims {$generated}", 1, $all, "contains GEN paths: {$generated}"));
    }
    changeJsonFixture($plan . 'write-scopes.json', static function (array &$data): void {
        $data['scopes']['T03']['uses_gen_set'] = true;
    }, static fn () => expectPlanCheck('N3 source opts into the GEN set', 1, $all, 'Only barrier tasks'));
    changeJsonFixture($plan . 'inventory/generated-files.json', static function (array &$data): void {
        array_pop($data['files']);
    }, static fn () => expectPlanCheck('N3 truncated GEN inventory', 1, $all, 'Expected 122 distinct GEN inventory paths'));

    foreach (['../etc/passwd', '/etc/passwd', 'C:\\etc\\passwd', 'modules/school/*', 'modules/school/?.php', 'modules/school/[ab].php'] as $path) {
        changeJsonFixture($plan . 'write-scopes.json', static function (array &$data) use ($path): void {
            $data['scopes']['T03']['modify'][] = $path;
        }, static fn () => expectPlanCheck("N4 forbidden path {$path}", 1, $all, 'forbidden'));
    }

    $card = $plan . 'tasks/T01-freeze-plan-contract.md';
    foreach (['и связанные файлы', 'обновить тесты при необходимости', 'etc.'] as $marker) {
        changeFixture($card, static fn (string $text) => str_replace("### Не трогать", "- {$marker}\n\n### Не трогать", $text),
            static fn () => expectPlanCheck("N5 section 3 marker {$marker}", 1, $all, 'forbidden scope marker'));
    }
    changeFixture($card, static fn (string $text) => str_replace('  - `tools/bin/plan-check`', '  - `tools/bin/*`', $text),
        static fn () => expectPlanCheck('N5 section 3 wildcard', 1, $all, 'wildcard scope path'));
    foreach (['**create:** tools/bin/*.php', 'tools/**/bin/**/plan-check'] as $declaration) {
        changeFixture($card, static fn (string $text) => str_replace("### Не трогать", "- {$declaration}\n\n### Не трогать", $text),
            static fn () => expectPlanCheck("N5 section 3 wildcard in {$declaration}", 1, $all, 'wildcard scope path'));
    }
    foreach ([
        'numbered item' => '  1. tools/bin/*.php',
        'bullet continuation' => "  - tools/bin/plan-check\n    tools/bin/*.php",
    ] as $case => $declaration) {
        changeFixture($card, static fn (string $text) => str_replace('  - `tools/bin/plan-check`', $declaration, $text),
            static fn () => expectPlanCheck("N5 section 3 wildcard in {$case}", 1, $all, 'T01 section 3 contains a wildcard scope path: tools/bin/*.php'));
    }
    changeFixture($card, static fn (string $text) => $text . "\n§8 quotes и связанные файлы, etc., and `modules/school/*`.\n",
        static fn () => expectPlanCheck('N5 marker and wildcard outside section 3', 0, $all));
    changeFixture($card, static fn (string $text) => str_replace('reviewer: [gpt-6.2-astra]', 'reviewer: [gemini-4-neon]', $text),
        static fn () => expectPlanCheck('card reviewer mismatch', 1, $all, 'Front matter mismatch for T01.reviewer'));
    changeFixture($card, static fn (string $text) => str_replace('## 8.', '## 9.', $text),
        static fn () => expectPlanCheck('missing required card heading', 1, $all, 'must have sections 1 through 8'));
    $duplicateSpec = $plan . 'specs/S00-duplicate.md';
    writeFixture($duplicateSpec, '# Duplicate spec');
    expectPlanCheck('ambiguous spec reference', 1, $all, 'spec S00 must resolve to one file');
    unlink($duplicateSpec);

    $diff = ['--verify-diff', 'T03', "--root={$root}"];
    expectPlanCheck('N6 out-of-scope diff', 1, [...$diff, '--files=packages/wire/src/ErrorCode.php,apps/school/composer.json'],
        'apps/school/composer.json');
    expectPlanCheck('N6 allowed normalized diff with T03 runtime log', 0, [
        ...$diff, '--files=./packages/wire//src/ErrorCode.php,plan/core-ench/evidence/T03.json,storage/hybrid/modernization/T03/check.log',
    ]);
    expectPlanCheck('N6 other task runtime log violates scope', 1, [
        ...$diff, '--files=storage/hybrid/modernization/T04/check.log',
    ], 'Write-scope violation for T03');
    expectPlanCheck('N6 barrier may write a GEN path', 0, [
        '--verify-diff', 'T08', "--root={$root}", '--files=architecture/generated/ast-facts/school.json',
    ]);
    expectPlanCheck('invalid CLI arguments', 64, [...$all, '--files=AGENTS.md'], 'Usage: plan-check');

    testGitDiffFixture($root);
    testEvidenceFixture($root);
}

function testEvidenceFixture(string $root): void
{
    $directory = $root . PLAN . 'evidence';
    if (! mkdir($directory, 0700)) {
        throw new RuntimeException("Cannot create evidence fixture directory {$directory}");
    }
    $file = $directory . '/T01.json';
    $evidence = [
        'schema_version' => 'edufy.plan-evidence.v1',
        'task_id' => 'T01',
        'slug' => 'freeze-plan-contract',
        'wave' => 0,
        'status' => 'done',
        'base_commit' => str_repeat('a', 40),
        'completed_at' => '2026-11-29T11:10:00Z',
        'modified_files' => [],
        'created_files' => ['tools/bin/plan-check', 'plan/core-ench/evidence/T01.json'],
        'canonical_metadata_deltas' => [],
        'checks' => [
            [
                'command' => 'php tools/bin/plan-check --all',
                'exit_code' => 0,
                'binding_mode' => 'php_cli',
                'log_path' => 'storage/hybrid/modernization/T01/plan-check-all.log',
                'summary' => 'Plan validated',
            ],
            [
                'command' => 'php tools/tests/plan-check.php',
                'exit_code' => 0,
                'binding_mode' => 'php_cli',
                'log_path' => 'storage/hybrid/modernization/T01/plan-check-tests.log',
                'summary' => 'Tests passed',
            ],
        ],
        'reviewer_traps_verified' => [['trap' => 'Example trap', 'verified' => true, 'note' => 'Fixture']],
        'deviations' => [],
    ];
    writeFixture($file, json_encode($evidence, JSON_THROW_ON_ERROR));
    $args = ['--verify-evidence', 'T01', "--root={$root}"];
    expectPlanCheck('N7 valid done evidence', 0, $args);

    foreach ([
        'exit_code' => [1, 'nonzero exit_code'],
        'summary' => ['Checks skipped', 'incomplete:'],
        'binding_mode' => ['not-run', 'incomplete:'],
        'log_path' => ['packages/wire/test.log', 'must be inside'],
    ] as $field => [$value, $diagnostic]) {
        changeJsonFixture($file, static function (array &$data) use ($field, $value): void {
            $data['checks'][0][$field] = $value;
        }, static fn () => expectPlanCheck("N7 invalid check {$field}", 1, $args, $diagnostic));
    }

    changeJsonFixture($file, static function (array &$data): void {
        $data['reviewer_traps_verified'][0]['verified'] = false;
    }, static fn () => expectPlanCheck('N7 unverified reviewer trap', 1, $args, 'Reviewer trap was not verified'));
    changeJsonFixture($file, static function (array &$data): void {
        $data['created_files'][] = 'apps/school/composer.json';
    }, static fn () => expectPlanCheck('N7 out-of-scope evidence path', 1, $args, 'out-of-scope path'));
    changeJsonFixture($file, static function (array &$data): void {
        array_pop($data['checks']);
    }, static fn () => expectPlanCheck('N7 missing required evidence command', 1, $args, 'Missing required evidence checks'));
    changeJsonFixture($file, static function (array &$data): void {
        $data['completed_at'] = '2026-02-30T11:10:00Z';
    }, static fn () => expectPlanCheck('N7 impossible UTC date', 1, $args, 'Invalid evidence completed_at date'));
    changeJsonFixture($file, static function (array &$data): void {
        $data['canonical_metadata_deltas'][] = [
            'target_barrier' => 'T02', 'kind' => 'contracts_export', 'reason' => 'Fixture', 'commands' => ['example'],
        ];
    }, static fn () => expectPlanCheck('N7 delta targets a source task', 1, $args, 'must target a later barrier'));
    changeJsonFixture($file, static function (array &$data): void {
        $data['status'] = 'blocked';
        $data['checks'][0]['exit_code'] = 1;
        $data['reviewer_traps_verified'][0]['verified'] = false;
    }, static function () use ($file, $args): void {
        expectPlanCheck('N7 blocked evidence can report failed checks and traps', 0, $args);
        changeJsonFixture($file, static function (array &$data): void {
            $data['checks'][0]['log_path'] = 'packages/wire/test.log';
        }, static fn () => expectPlanCheck('N7 blocked evidence log must be inside the task log directory', 1, $args, 'must be inside'));
    });

    $sourceFile = $directory . '/T03.json';
    $sourceEvidence = array_replace($evidence, [
        'task_id' => 'T03',
        'slug' => 'wire-contention-and-replay-phases',
        'wave' => 1,
        'status' => 'blocked',
        'created_files' => [],
        'checks' => [],
        'canonical_metadata_deltas' => [
            ['target_barrier' => 'T08', 'kind' => 'contracts_export', 'reason' => 'Fixture', 'commands' => ['example']],
        ],
    ]);
    writeFixture($sourceFile, json_encode($sourceEvidence, JSON_THROW_ON_ERROR));
    $sourceArgs = ['--verify-evidence', 'T03', "--root={$root}"];
    expectPlanCheck('N7 T03 delta targets the nearest later barrier T08', 0, $sourceArgs);
    changeJsonFixture($sourceFile, static function (array &$data): void {
        $data['canonical_metadata_deltas'][0]['target_barrier'] = 'T17';
    }, static fn () => expectPlanCheck('N7 T03 delta skips T08 for T17', 1, $sourceArgs, 'nearest later barrier'));
}

try {
    expectPlanCheck('real repository', 0, ['--all'], '46 tasks, 14 waves, 122 GEN paths');
    $root = sys_get_temp_dir() . '/edufy-plan-check-[fixture]-' . bin2hex(random_bytes(8));
    if (! mkdir($root, 0700)) {
        throw new RuntimeException("Cannot create fixture root {$root}");
    }
    try {
        copyPlanFixture($root);
        testPlanFixtures($root);
    } finally {
        cleanupPlanFixture($root);
    }
    echo "PASS plan-check self-tests (N1–N7)\n";
} catch (RuntimeException $error) {
    fwrite(STDERR, "FAIL: {$error->getMessage()}\n");
    exit(1);
}
