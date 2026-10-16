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
    $original = "{\n  \"schema_version\": 1,\n  \"earlier\": {\"files\": [{\"status\": \"pending:C4.2\"}]},\n  \"last\": {\"files\": [{\"status\": \"pending:C4.2\", \"note\": \"escaped \\\"quote\\\" and } ] braces\"}]}\n}\n";
    $changed = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    $changed['last']['files'][0]['status'] = 'moved';
    $last = ledgerSections($changed, ['last'], $original);
    expect(json_decode($last, true, flags: JSON_THROW_ON_ERROR))->toBe($changed)
        ->and(str_starts_with($last, substr($original, 0, strpos($original, '"last"'))))->toBe(true);
    $changed['earlier']['files'][0]['status'] = 'moved';
    expect(json_decode(ledgerSections($changed, ['earlier', 'last'], $original), true, flags: JSON_THROW_ON_ERROR))->toBe($changed);
});
