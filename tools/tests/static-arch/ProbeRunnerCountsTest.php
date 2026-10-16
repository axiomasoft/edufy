<?php

declare(strict_types=1);

use function EdufyTools\Probe\green;
use function EdufyTools\Probe\ledgerSections;
use function EdufyTools\Probe\runnerFiles;

require_once dirname(__DIR__, 2).'/bin/lib/probe-results.php';

/** Tool accounting fixture only; its counts are never business acceptance evidence. */
function withProbeReport(array $counts, Closure $check): void
{
    $root = sys_get_temp_dir().'/edufy-probe-counts-'.bin2hex(random_bytes(6));
    $directory = $root.'/storage/hybrid/local/l1234567890';
    mkdir($directory, 0700, true);
    $file = 'modules/ai/AiCore/tests/Feature/ExampleTest.php';
    file_put_contents($directory.'/AiCore.json', json_encode(['kind' => 'module', 'suite' => 'integration', 'files' => [$file => $counts]], JSON_THROW_ON_ERROR));
    try {
        $check($root, 'test: result storage/hybrid/local/l1234567890/AiCore.json', $file);
    } finally {
        unlink($directory.'/AiCore.json');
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
