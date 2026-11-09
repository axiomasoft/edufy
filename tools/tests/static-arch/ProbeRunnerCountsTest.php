<?php

declare(strict_types=1);

use function EdufyTools\Probe\green;
use function EdufyTools\Probe\ledgerSections;
use function EdufyTools\Probe\runnerFiles;

require_once dirname(__DIR__, 2).'/bin/lib/probe-results.php';

/** Tool accounting fixture only; its counts are never business acceptance evidence. */
function withProbeReport(array $counts, Closure $check, array $companions = []): void
{
    $root = sys_get_temp_dir().'/edufy-probe-counts-'.bin2hex(random_bytes(6));
    $directory = $root.'/storage/hybrid/local/l1234567890';
    mkdir($directory, 0700, true);
    $file = 'modules/ai/AiCore/tests/Feature/ExampleTest.php';
    file_put_contents($directory.'/AiCore.json', json_encode(['kind' => 'module', 'service' => 'ai', 'suite' => 'integration', 'files' => [$file => $counts]], JSON_THROW_ON_ERROR));
    $output = 'test: result storage/hybrid/local/l1234567890/AiCore.json';
    foreach ($companions as $name => $summary) {
        file_put_contents($directory.'/'.$name.'.json', json_encode($summary, JSON_THROW_ON_ERROR));
        $output .= "\ntest: result storage/hybrid/local/l1234567890/".$name.'.json';
    }
    try {
        $check($root, $output, $file);
    } finally {
        foreach (glob($directory.'/*.json') as $report) {
            unlink($report);
        }
        foreach ([$directory, dirname($directory), dirname($directory, 2), dirname($directory, 3), $root] as $path) {
            rmdir($path);
        }
    }
}

it('uses actual dataset counts from the runner summary for migration records', function (): void {
    withProbeReport(['passed' => 7, 'failed' => 0, 'errors' => 0, 'skipped' => 0], function (string $root, string $output, string $file): void {
        $facts = runnerFiles($root, 'ai', $output);
        expect($facts[$file]['passed'])->toBe(7)->and(green($facts[$file]))->toBe(true);
    });
});

it('ignores empty companion reports without treating them as executed tests', function (): void {
    $counts = ['passed' => 7, 'failed' => 0, 'errors' => 0, 'skipped' => 0];
    $empty = ['kind' => 'module', 'service' => 'ai', 'suite' => 'integration', 'tests' => 0];
    withProbeReport($counts, function (string $root, string $output, string $file) use ($counts): void {
        expect(runnerFiles($root, 'ai', $output))->toBe([$file => $counts]);
        $emptyOnly = implode("\n", array_slice(explode("\n", $output), 1));
        expect(runnerFiles($root, 'ai', $emptyOnly))->toBe([]);
    }, [
        'Deferred' => $empty + ['status' => 'no-tests', 'exit' => 3],
        'Skeleton' => $empty + ['status' => 'skeleton', 'exit' => 0],
    ]);
});

it('refuses missing execution facts and contradictory empty companion reports', function (): void {
    $counts = ['passed' => 7, 'failed' => 0, 'errors' => 0, 'skipped' => 0];
    $empty = ['kind' => 'module', 'service' => 'ai', 'suite' => 'integration', 'tests' => 0, 'status' => 'no-tests', 'exit' => 3];
    foreach ([['status' => 'passed', 'exit' => 0], ['tests' => 1], ['passed' => 1], ['exit' => 1], ['service' => 'content']] as $change) {
        withProbeReport($counts, function (string $root, string $output): void {
            $refused = false;
            try {
                runnerFiles($root, 'ai', $output);
            } catch (RuntimeException $error) {
                $refused = str_contains($error->getMessage(), 'invalid runner summary');
            }
            expect($refused)->toBe(true);
        }, ['Invalid' => array_replace($empty, $change)]);
    }
});

it('does not promote empty skipped failed or erroneous file runs', function (): void {
    foreach ([['passed' => 0], ['skipped' => 1], ['failed' => 1], ['errors' => 1]] as $change) {
        $counts = array_replace(['passed' => 7, 'failed' => 0, 'errors' => 0, 'skipped' => 0], $change);
        expect(green($counts))->toBe(false);
    }
});

it('refuses a PASS header without canonical runner facts', function (): void {
    $refused = false;
    try {
        runnerFiles(sys_get_temp_dir(), 'ai', 'PASS ExampleTest');
    } catch (RuntimeException $error) {
        $refused = str_contains($error->getMessage(), 'no canonical JUnit summary');
    }
    expect($refused)->toBe(true);
});

it('rejects malformed actual counts rather than coercing them into a pass', function (): void {
    withProbeReport(['passed' => '7', 'failed' => 0, 'errors' => 0, 'skipped' => 0], function (string $root, string $output): void {
        $refused = false;
        try {
            runnerFiles($root, 'ai', $output);
        } catch (RuntimeException $error) {
            $refused = str_contains($error->getMessage(), 'invalid actual counts');
        }
        expect($refused)->toBe(true);
    });
});

it('rewrites earlier and final ledger sections without losing a closing bracket or outside bytes', function (): void {
    $original = "{\n  \"schema_version\": 1,\n  \"earlier\": {\"files\": [{\"status\": \"pending:example.owner-acceptance\"}]},\n  \"last\": {\"files\": [{\"status\": \"pending:example.owner-acceptance\", \"note\": \"escaped \\\"quote\\\" and } ] braces\"}]}\n}\n";
    $changed = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    $changed['last']['files'][0]['status'] = 'moved';
    $last = ledgerSections($changed, ['last'], $original);
    expect(json_decode($last, true, flags: JSON_THROW_ON_ERROR))->toBe($changed)
        ->and(str_starts_with($last, substr($original, 0, strpos($original, '"last"'))))->toBe(true);
    $changed['earlier']['files'][0]['status'] = 'moved';
    expect(json_decode(ledgerSections($changed, ['earlier', 'last'], $original), true, flags: JSON_THROW_ON_ERROR))->toBe($changed);
});

/** Runs the real probe against disposable tool-accounting inputs and a deterministic runner fixture. */
function withProbeCommand(array $rows, array $reports, Closure $check, array $arguments = [], bool $fatalFirst = false): void
{
    $root = sys_get_temp_dir().'/edufy-probe-writer-'.bin2hex(random_bytes(6));
    mkdir($root.'/tools/bin/lib', 0700, true);
    mkdir($root.'/architecture/ledger', 0700, true);
    mkdir($root.'/storage/hybrid/local/l1234567890', 0700, true);
    foreach (['probe', 'lib/test-ledger.php', 'lib/probe-results.php'] as $file) {
        copy(dirname(__DIR__, 2).'/bin/'.$file, $root.'/tools/bin/'.$file);
    }
    $ledger = ['schema_version' => 2,
        'history' => ['files' => array_map(static fn (array $row): array => ['file' => $row['file'], 'status' => 'pending:example.owner-acceptance'], $rows)],
        'active' => ['schema_version' => '1', 'obligations' => ['example.owner-acceptance' => ['deferral_allowed' => true]],
            'files' => array_map(static fn (array $row): array => $row + ['runner_results' => [], 'dependency_scan_exempt' => false, 'original_sha256' => null], $rows),
            'dependency_scan_exempt_files' => []],
    ];
    $original = json_encode($ledger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $original = preg_replace_callback('/^( +)/m', static fn (array $match): string => str_repeat(' ', intdiv(strlen($match[1]), 2)), $original)."\n";
    file_put_contents($root.'/architecture/ledger/test-migration.json', $original);
    file_put_contents($root.'/fixture.json', json_encode(['reports' => $reports, 'fatal_first' => $fatalFirst], JSON_THROW_ON_ERROR));
    file_put_contents($root.'/tools/bin/test', <<<'PHP'
<?php
$root = dirname(__DIR__, 2);
$ledger = json_decode(file_get_contents($root.'/architecture/ledger/test-migration.json'), true, flags: JSON_THROW_ON_ERROR);
file_put_contents($root.'/observed.jsonl', json_encode($ledger)."\n", FILE_APPEND);
$fixture = json_decode(file_get_contents($root.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
if ($fixture['fatal_first'] && count(file($root.'/observed.jsonl')) === 1) {
    echo "\n Error\n Missing fixture trait\n at /app/modules/ai/AiCore/tests/Feature/BrokenTest.php:10\n";
    exit(255);
}
foreach ($fixture['reports'] as $name => $summary) {
    $relative = 'storage/hybrid/local/l1234567890/'.$name.'.json';
    file_put_contents($root.'/'.$relative, json_encode($summary));
    echo 'test: result '.$relative."\n";
}
PHP);
    try {
        $command = [PHP_BINARY, $root.'/tools/bin/probe', 'example.owner-acceptance', 'ai', '--keep-log='.$root.'/probe.log', ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (! is_resource($process)) {
            throw new RuntimeException('probe fixture command did not start');
        }
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $check($root, $original, $exit, $output);
    } finally {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($root);
    }
}

it('restores original bytes and never probes shadowed historical pending rows', function (): void {
    $pending = 'modules/ai/AiCore/tests/Feature/PendingTest.php';
    $moved = 'modules/ai/AiCore/tests/Feature/NativeTest.php';
    $replaced = 'modules/ai/AiCore/tests/Feature/ReplacedTest.php';
    $outside = 'modules/content/Library/tests/Feature/ElsewhereTest.php';
    $counts = ['passed' => 7, 'failed' => 0, 'errors' => 0, 'skipped' => 0];
    withProbeCommand([
        ['file' => $pending, 'status' => 'pending:example.owner-acceptance'],
        ['file' => $moved, 'status' => 'moved'],
        ['file' => $replaced, 'status' => 'replaced_by:'.$moved],
        ['file' => $outside, 'status' => 'pending:example.owner-acceptance'],
    ], ['AiCore' => ['kind' => 'module', 'service' => 'ai', 'suite' => 'integration', 'files' => [$pending => $counts, $moved => $counts]]],
        function (string $root, string $original, int $exit, string $output) use ($outside): void {
            expect($exit)->toBe(0)->and(file_get_contents($root.'/architecture/ledger/test-migration.json'))->toBe($original)
                ->and($output)->toContain('1 pending:example.owner-acceptance, 1 green')
                ->and($output)->toContain('outside modules/ai');
            $seen = json_decode(trim(file_get_contents($root.'/observed.jsonl')), true, flags: JSON_THROW_ON_ERROR);
            expect(array_column($seen['active']['files'], 'status'))->toBe(['moved', 'moved', 'replaced_by:modules/ai/AiCore/tests/Feature/NativeTest.php', 'pending:example.owner-acceptance'])
                ->and($seen['history'])->toBe(json_decode($original, true)['history'])
                ->and($seen['active']['files'][3]['file'])->toBe($outside);
        });
    withProbeCommand([['file' => $moved, 'status' => 'moved'], ['file' => $replaced, 'status' => 'replaced_by:'.$moved]], [],
        function (string $root, string $original, int $exit, string $output): void {
            expect($exit)->toBe(0)->and(file_exists($root.'/observed.jsonl'))->toBe(false)
                ->and(file_get_contents($root.'/architecture/ledger/test-migration.json'))->toBe($original)
                ->and($output)->toContain('no pending:example.owner-acceptance');
        }, ['--apply']);
});

it('applies only nonempty green per-file facts and preserves all other active and historical records', function (): void {
    $files = [];
    $counts = [];
    foreach (['Green', 'Zero', 'Skipped', 'Failed', 'Errors', 'Unknown'] as $name) {
        $file = 'modules/ai/AiCore/tests/Feature/'.$name.'Test.php';
        $files[] = ['file' => $file, 'status' => 'pending:example.owner-acceptance', 'runner_results' => [['old' => ['passed' => 2]]]];
        if ($name !== 'Unknown') {
            $counts[$file] = ['passed' => $name === 'Zero' ? 0 : 7, 'failed' => $name === 'Failed' ? 1 : 0, 'errors' => $name === 'Errors' ? 1 : 0, 'skipped' => $name === 'Skipped' ? 1 : 0];
        }
    }
    withProbeCommand($files, ['AiCore' => ['kind' => 'module', 'service' => 'ai', 'suite' => 'integration', 'files' => $counts]],
        function (string $root, string $original, int $exit, string $output) use ($counts): void {
            $before = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
            $after = json_decode(file_get_contents($root.'/architecture/ledger/test-migration.json'), true, flags: JSON_THROW_ON_ERROR);
            $expected = $before;
            $expected['active']['files'][0]['status'] = 'moved';
            $expected['active']['files'][0]['note'] = 'fixture actual counts';
            $expected['active']['files'][0]['runner_results'][] = ['integration' => reset($counts)];
            expect($exit)->toBe(0)->and($after)->toBe($expected)
                ->and($output)->toContain('1 green, 4 red, 1 not run');
            $prefix = substr($original, 0, strpos($original, '"active"'));
            expect(str_starts_with(file_get_contents($root.'/architecture/ledger/test-migration.json'), $prefix))->toBe(true);
        }, ['--apply', '--note=fixture actual counts']);
});

it('restores bytes on absent malformed and empty runner facts without applying a result', function (): void {
    $file = 'modules/ai/AiCore/tests/Feature/PendingTest.php';
    $base = ['kind' => 'module', 'service' => 'ai', 'suite' => 'integration'];
    foreach ([[], ['AiCore' => $base + ['files' => [$file => ['passed' => '7', 'failed' => 0, 'errors' => 0, 'skipped' => 0]]]],
        ['AiCore' => $base + ['status' => 'no-tests', 'exit' => 3, 'tests' => 0]]] as $reports) {
        withProbeCommand([['file' => $file, 'status' => 'pending:example.owner-acceptance']], $reports,
            function (string $root, string $original, int $exit): void {
                expect($exit)->toBe(1)->and(file_get_contents($root.'/architecture/ledger/test-migration.json'))->toBe($original);
            }, ['--apply']);
    }
});

it('retains a loading failure while retrying other pending files and honoring the owner filter', function (): void {
    $broken = 'modules/ai/AiCore/tests/Feature/BrokenTest.php';
    $good = 'modules/ai/AiCore/tests/Feature/GoodTest.php';
    $counts = ['passed' => 3, 'failed' => 0, 'errors' => 0, 'skipped' => 0];
    $rows = [['file' => $broken, 'status' => 'pending:example.owner-acceptance'], ['file' => $good, 'status' => 'pending:example.owner-acceptance']];
    $reports = ['AiCore' => ['kind' => 'module', 'service' => 'ai', 'suite' => 'integration', 'files' => [$good => $counts]]];
    withProbeCommand($rows, $reports, function (string $root, string $original, int $exit, string $output): void {
        $seen = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($root.'/observed.jsonl', FILE_IGNORE_NEW_LINES));
        expect($exit)->toBe(0)->and(count($seen))->toBe(2)
            ->and(array_column($seen[1]['active']['files'], 'status'))->toBe(['pending:example.owner-acceptance', 'moved'])
            ->and($output)->toContain('fatal while loading modules/ai/AiCore/tests/Feature/BrokenTest.php')
            ->and($output)->toContain('1 green, 1 red, 0 not run')
            ->and(file_get_contents($root.'/architecture/ledger/test-migration.json'))->toBe($original);
    }, [], true);
    withProbeCommand($rows, $reports, function (string $root, string $original, int $exit): void {
        $seen = json_decode(trim(file_get_contents($root.'/observed.jsonl')), true, flags: JSON_THROW_ON_ERROR);
        expect($exit)->toBe(0)->and(array_column($seen['active']['files'], 'status'))->toBe(['pending:example.owner-acceptance', 'moved'])
            ->and(file_get_contents($root.'/architecture/ledger/test-migration.json'))->toBe($original);
    }, ['--only=GoodTest']);
});

it('refuses a referenced runner report that is missing on disk', function (): void {
    $refused = false;
    try {
        runnerFiles(sys_get_temp_dir(), 'ai', 'test: result storage/hybrid/local/l0123456789/Missing.json');
    } catch (RuntimeException $error) {
        $refused = str_contains($error->getMessage(), 'missing runner summary');
    }
    expect($refused)->toBe(true);
});
