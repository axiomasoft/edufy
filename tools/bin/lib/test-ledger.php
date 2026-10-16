<?php

declare(strict_types=1);

/*
 * `tools/bin/test ledger` (A4.1): completeness of architecture/ledger/test-migration.json.
 * Every legacy test file — everything under the root tests/ and every modules/<s>/<M>/tests/**\/*Test.php — has a latest
 * status (sections in file order, later sections override) that is one of:
 *   moved                       the file exists; module tests additionally carry a runner result (a4_1.files or a later
 *                               section's new_or_changed, e.g. tests added in A4.2)
 *   pending:<iteration>         a known iteration after the newest ledger section (A5.2: after A5.2)
 *   replaced_by:<test>          non-empty
 *   obsolete:<requirement>      non-empty
 * Exit 0 complete, 1 violations.
 */

namespace EdufyTools;

const ITERATIONS = ['P0', 'A2.1', 'A2.2', 'A2.3', 'A2.4', 'A2.5', 'A3.1', 'A3.2', 'A4.1', 'A4.2', 'A5.1', 'A5.2',
    'B1.1', 'B1.2', 'B2.1', 'B2.2', 'B3.1', 'B3.2', 'B4.1', 'B4.2', 'B5.1',
    'C5.1', 'C1.1', 'C1.2', 'C2.1', 'C2.2', 'C3.1', 'C3.2', 'C4.1', 'C4.2', 'C4.3', 'C5.2', 'C6.1', 'C6.2',
    'D1.1', 'D2.1', 'D2.2', 'D3.1', 'D3.2', 'D4.1'];

/**
 * Historical source stays in the ledger and on disk, but its replacement runs at its actual owner.
 * Exclusions are accounting facts, never executed or passed tests.
 *
 * @param  list<string>  $discovered
 * @param  array<string, array{status: string}>  $ledger
 * @return array{files: list<string>, deferred: array<string, string>, excluded: array<string, string>}
 */
function partitionModuleTests(array $discovered, array $ledger): array
{
    $files = $deferred = $excluded = [];
    foreach ($discovered as $file) {
        $status = $ledger[$file]['status'] ?? null;
        if ($status !== null && (str_starts_with($status, 'pending:') || $status === 'blocked')) {
            $deferred[$file] = $status;
        } elseif ($status !== null && (str_starts_with($status, 'replaced_by:') || str_starts_with($status, 'obsolete:'))) {
            if (trim(explode(':', $status, 2)[1]) === '') {
                throw new \RuntimeException('Historical test disposition requires a target or requirement: '.$file);
            }
            $excluded[$file] = $status;
        } else {
            $files[] = $file;
        }
    }

    return ['files' => $files, 'deferred' => $deferred, 'excluded' => $excluded];
}

/** @return list<string> */
function legacyTestFiles(): array
{
    $out = [];
    $walk = static function (string $dir, bool $onlyTests) use (&$out): void {
        if (! is_dir(root().'/'.$dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(root().'/'.$dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $rel = substr($file->getPathname(), strlen(root()) + 1);
            if (! $onlyTests || str_ends_with($rel, 'Test.php')) {
                $out[] = $rel;
            }
        }
    };
    $walk('tests', false);
    foreach (glob(root().'/modules/*/*/tests', GLOB_ONLYDIR) ?: [] as $dir) {
        $walk(substr($dir, strlen(root()) + 1), true);
    }
    sort($out);

    return $out;
}

function ledgerCheck(array $opts): int
{
    $statuses = ledgerStatuses();
    $ledger = readJson(root().'/'.LEDGER);
    // A module test is verified by a recorded runner result in a4_1 or any later section (new tests, A4.2+).
    $verified = [];
    foreach ($ledger as $section => $value) {
        if (! is_array($value) || array_is_list($value)) {
            continue;
        }
        foreach ($value['files'] ?? $value['new_or_changed'] ?? [] as $entry) {
            if (is_array($entry) && isset($entry['result'], $entry['file'])) {
                $verified[$entry['file']] = true;
            }
        }
    }
    // pending:<iteration> must name an iteration after the newest ledger section (a4_1, …, a5_2): a pending status on
    // an iteration that already ran is a violation (A5.2), so deferrals cannot outlive their iteration silently.
    $newest = 'A4.1';
    foreach (array_keys($ledger) as $section) {
        if (preg_match('/^([a-d])(\d)_(\d)$/D', (string) $section, $m) === 1) {
            $id = strtoupper($m[1]).$m[2].'.'.$m[3];
            if (in_array($id, ITERATIONS, true) && array_search($id, ITERATIONS, true) > array_search($newest, ITERATIONS, true)) {
                $newest = $id;
            }
        }
    }
    $after = array_slice(ITERATIONS, array_search($newest, ITERATIONS, true) + 1);
    $violations = [];
    $counts = [];
    foreach (legacyTestFiles() as $file) {
        $status = $statuses[$file]['status'] ?? null;
        $kind = $status === null ? 'missing' : explode(':', $status, 2)[0];
        $counts[$kind] = ($counts[$kind] ?? 0) + 1;
        $problem = match (true) {
            $status === null => 'no ledger status',
            $status === 'moved' => str_starts_with($file, 'modules/') && ! isset($verified[$file]) ? 'moved module test without a runner result' : null,
            str_starts_with($status, 'pending:') => in_array(substr($status, 8), $after, true) ? null : "pending on '".substr($status, 8)."' (not an iteration after {$newest})",
            str_starts_with($status, 'replaced_by:'), str_starts_with($status, 'obsolete:') => trim(explode(':', $status, 2)[1]) === '' ? 'empty target/requirement' : null,
            default => "unknown status '{$status}'",
        };
        if ($problem !== null) {
            $violations[] = "{$file}: {$problem}";
        }
    }
    ksort($counts);
    $summary = ['files' => array_sum($counts), 'by_status' => $counts, 'violations' => $violations];
    printf("test ledger: %d legacy test files, %s; violations %d\n", $summary['files'],
        implode(', ', array_map(static fn (string $k, int $v): string => "{$k} {$v}", array_keys($counts), $counts)), count($violations));
    foreach (array_slice($violations, 0, 40) as $v) {
        fwrite(STDERR, "  {$v}\n");
    }
    if (isset($opts['out']) && is_string($opts['out'])) {
        writeJson($opts['out'], $summary, 2);
    }

    return $violations === [] ? 0 : 1;
}
