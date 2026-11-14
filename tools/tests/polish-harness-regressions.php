<?php

declare(strict_types=1);

namespace EdufyPolishHarnessRegression;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Host-only checks of the actual runner functions, a disposable Git repository and the real suite control flow. */
$repository = dirname(__DIR__, 2);
$temporary = $repository.'/storage/hybrid/polish-harness-'.bin2hex(random_bytes(8));
mkdir($temporary, 0700, true);
$passed = 0;
$check = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$run = static function (array $command, ?string $cwd = null, array $environment = []): array {
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd,
        array_replace(getenv(), $environment));
    if (! is_resource($process)) {
        throw new RuntimeException('Could not launch regression child.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), trim($stdout), trim($stderr)];
};
$git = static function (string $directory, string ...$arguments) use ($run): string {
    [$exit, $stdout, $stderr] = $run(['git', '-C', $directory, ...$arguments]);
    if ($exit !== 0) {
        throw new RuntimeException('Fixture Git failed: '.$stderr);
    }

    return $stdout;
};
/** Extract declarations only; loading the runner itself would dispatch its CLI. */
$loadFunctions = static function (string $path, array $names): void {
    $tokens = token_get_all(file_get_contents($path));
    $found = [];
    for ($index = 0; $index < count($tokens); $index++) {
        if (! is_array($tokens[$index]) || $tokens[$index][0] !== T_FUNCTION) {
            continue;
        }
        $nameIndex = $index + 1;
        while (is_array($tokens[$nameIndex]) && $tokens[$nameIndex][0] === T_WHITESPACE) {
            $nameIndex++;
        }
        if (! is_array($tokens[$nameIndex]) || ! in_array($tokens[$nameIndex][1], $names, true)) {
            continue;
        }
        $name = $tokens[$nameIndex][1];
        $source = '';
        $depth = 0;
        $opened = false;
        do {
            $token = $tokens[$index++];
            $source .= is_array($token) ? $token[1] : $token;
            if ($token === '{') {
                $opened = true;
                $depth++;
            } elseif ($token === '}') {
                $depth--;
            }
        } while (! $opened || $depth > 0);
        eval('namespace '.__NAMESPACE__.'; use RuntimeException; use FilesystemIterator; use RecursiveDirectoryIterator; use RecursiveIteratorIterator; use SplFileInfo; '.$source);
        $found[] = $name;
        $index--;
    }
    sort($found);
    sort($names);
    if ($found !== $names) {
        throw new RuntimeException('Missing production function declarations from '.$path);
    }
};

function root(): string
{
    return $GLOBALS['polishFixtureRoot'];
}

function base_path(string $path = ''): string
{
    return $GLOBALS['polishFixtureRoot'].($path === '' ? '' : '/'.$path);
}

try {
    $loadFunctions($repository.'/tools/bin/test', ['classify', 'revisionGitDir', 'revisionDirs', 'revisionAt', 'revision']);
    $loadFunctions($repository.'/tests/Feature/Invariants/Communications/Inv58_DigestBatchWriterTest.php',
        ['communicationsDigestFlagMatches', 'communicationsDigestFlagViolation']);
    $loadFunctions($repository.'/tests/Feature/Schema/CommunicationsSchemaTest.php', ['communicationsForeignPackageForeignKeys']);
    $empty = ['tests' => 0, 'failed' => 0, 'errors' => 0, 'skipped' => 0];
    $check(classify($empty, 0) === 'no-tests' && classify($empty, 5) === 'no-tests', 'zero tests remain no-tests regardless of PHPUnit empty-suite exit');
    $check(classify(array_replace($empty, ['tests' => 1]), 0) === 'passed', 'successful nonempty result stays passed');
    $check(classify(array_replace($empty, ['tests' => 1]), 1) === 'failed', 'nonzero child stays failed');
    $check(classify(array_replace($empty, ['tests' => 1, 'skipped' => 1]), 0) === 'skipped', 'skipped tests do not pass');
    $check(classify(null, 0) === 'failed' && classify(array_replace($empty, ['tests' => 1, 'failed' => 1]), 0) === 'failed', 'missing or failing report does not pass');

    $checkout = $temporary.'/normal';
    mkdir($checkout);
    $git($checkout, 'init', '--initial-branch=main');
    $git($checkout, '-c', 'user.name=Polish Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '--allow-empty', '-m', 'fixture');
    $sha = $git($checkout, 'rev-parse', 'HEAD');
    $GLOBALS['polishFixtureRoot'] = $checkout;
    $check(revision() === $sha, 'ordinary .git loose branch preserves SHA');
    $linked = $temporary.'/linked checkout';
    $git($checkout, 'worktree', 'add', '--no-checkout', '-b', 'fixture-linked', $linked);
    $GLOBALS['polishFixtureRoot'] = $linked;
    $check(is_file($linked.'/.git') && revision() === $sha, 'linked .git resolves loose shared ref');
    $git($checkout, 'pack-refs', '--all', '--prune');
    $check(! is_file($checkout.'/.git/refs/heads/fixture-linked') && revision() === $sha, 'linked .git resolves packed shared ref');
    $GLOBALS['polishFixtureRoot'] = $checkout;
    $check(revision() === $sha, 'ordinary .git packed branch preserves SHA');
    $git($linked, '-c', 'user.name=Polish Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '--allow-empty', '-m', 'linked fixture');
    $latest = $git($linked, 'rev-parse', 'HEAD');
    $GLOBALS['polishFixtureRoot'] = $linked;
    $check($latest !== $sha && revision() === $latest, 'linked loose ref takes precedence after packed ref advances');
    $git($linked, 'checkout', '--detach', $sha);
    $check(revision() === $sha, 'detached linked HEAD resolves its own commit');
    $pointer = trim(substr(file_get_contents($linked.'/.git'), strlen('gitdir: ')));
    file_put_contents($linked.'/.git', 'gitdir: ../normal/.git/worktrees/'.basename($pointer)."\n");
    $check(revision() === $sha, 'relative linked gitdir resolves from .git file directory');
    $GLOBALS['polishFixtureRoot'] = $temporary.'/not-a-checkout';
    $check(revision() === null, 'outside a checkout revision is null');

    $GLOBALS['polishFixtureRoot'] = $repository;
    $check(communicationsDigestFlagMatches() === [
        'modules/notifications/Notifications/src/Application/Digest/DigestJob.php',
        'modules/notifications/Notifications/src/Infrastructure/Detectors/DigestFlagWriterDetector.php',
    ], 'digest scan preserves the real source matches');
    $check(communicationsForeignPackageForeignKeys() === [], 'migration scan preserves the clean result');
    $emptyModules = $temporary.'/empty-modules';
    mkdir($emptyModules);
    foreach ([$temporary.'/missing-modules', $emptyModules] as $modules) {
        foreach (['communicationsDigestFlagMatches', 'communicationsForeignPackageForeignKeys'] as $name) {
            try {
                (__NAMESPACE__.'\\'.$name)($modules);
                throw new RuntimeException('FAIL empty or missing source tree passed '.$name);
            } catch (RuntimeException $error) {
                $check(! str_starts_with($error->getMessage(), 'FAIL '), $name.' refuses '.basename($modules));
            }
        }
    }
    $module = $temporary.'/fixture-modules/notifications/Notifications';
    mkdir($module.'/src/Application', 0700, true);
    mkdir($module.'/database/migrations', 0700, true);
    $badPath = 'modules/notifications/Notifications/src/Application/BadWriter.php';
    $writer = '<?php $notification->update(["delivered_in_digest" => true]);';
    file_put_contents($module.'/src/Application/BadWriter.php', $writer);
    file_put_contents($module.'/database/migrations/create_probe_table.php', "<?php \$table->foreign('id')->references('id')->on('chatom_messages');\n");
    $check(communicationsDigestFlagMatches($temporary.'/fixture-modules') === [$badPath]
        && communicationsDigestFlagViolation($badPath, $writer) === $badPath, 'digest scan detects a real forbidden writer');
    $check(communicationsDigestFlagViolation('modules/notifications/Notifications/src/Application/Digest/DigestJob.php', $writer) === null
        && communicationsDigestFlagViolation('modules/notifications/Notifications/src/Infrastructure/Detectors/Detector.php', $writer) === null
        && communicationsDigestFlagViolation($badPath, str_replace('true', 'false', $writer)) === null, 'digest writer allowlist and false assignment are unchanged');
    $check(communicationsForeignPackageForeignKeys($temporary.'/fixture-modules') === [
        'modules/notifications/Notifications/database/migrations/create_probe_table.php:1',
    ], 'migration scan detects a forbidden package foreign key');

    $fixture = $temporary.'/suite';
    mkdir($fixture.'/tools/bin/lib', 0700, true);
    mkdir($fixture.'/apps/school', 0700, true);
    mkdir($fixture.'/modules/school/Journal', 0700, true);
    copy($repository.'/tools/bin/suite', $fixture.'/tools/bin/suite');
    mkdir($fixture.'/mock-bin');
    file_put_contents($fixture.'/mock-bin/docker', '#!/usr/bin/env bash'."\n".'printf docker-called > "$MOCK_DOCKER_LOG"; exit 97'."\n");
    chmod($fixture.'/mock-bin/docker', 0700);
    file_put_contents($fixture.'/apps/school/service.json', '{"modules":["Journal"]}');
    file_put_contents($fixture.'/tools/bin/lib/heavy-run.sh', 'heavy_lock() { return "$MOCK_LOCK_EXIT"; }'."\n");
    file_put_contents($fixture.'/tools/bin/lib/timing.sh', <<<'SH'
        timing_start() { printf '%s\n' "$1"; }
        timing_end() { [ "$1" != "${MOCK_TIMING_FAIL_SPAN:-}" ] || return 43; }
        # End the disposable run at preflight: no container/network/vendor action is reached.
        timed() { [ "$1" != preflight ] || exit "$MOCK_FINISH_EXIT"; shift; "$@"; }
        SH);
    foreach ([
        ['failed admission preserves 75', 75, 'lock.heavy', 0, 75],
        ['successful admission fails when timing fails', 0, 'lock.heavy', 0, 1],
        ['failed run preserves 19 on suite timing failure', 0, 'suite', 19, 19],
        ['no-tests exit preserves 3 on suite timing failure', 0, 'suite', 3, 3],
        ['successful run fails when suite timing fails', 0, 'suite', 0, 1],
        ['successful run and timing stay successful', 0, '', 0, 0],
    ] as [$name, $lockExit, $failedSpan, $finishExit, $expected]) {
        [$exit, $output, $errors] = $run(['bash', $fixture.'/tools/bin/suite', 'school', 'Journal', 'unit'], null,
            ['MOCK_LOCK_EXIT' => (string) $lockExit, 'MOCK_TIMING_FAIL_SPAN' => $failedSpan,
                'MOCK_FINISH_EXIT' => (string) $finishExit, 'PATH' => $fixture.'/mock-bin:'.getenv('PATH'),
                'MOCK_DOCKER_LOG' => $fixture.'/docker-called', 'EDUFY_TIMING_PARENT' => '', 'EDUFY_TIMING_FILE' => '']);
        $check($exit === $expected, $name.' (exit '.$exit.'): '.$errors);
    }
    $check(! is_file($fixture.'/docker-called'), 'suite timing cases never invoke Docker');
    echo "polish harness: {$passed} checks passed (host only, no Docker)\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($temporary);
    unset($GLOBALS['polishFixtureRoot']);
}
