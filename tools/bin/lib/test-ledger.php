<?php

declare(strict_types=1);

/*
 * Current test dispositions live only in the versioned active snapshot. Historical sections are immutable trace.
 * Pending files reference domain obligations with explicit deferral permission; a recorded runner result is an
 * accounting fact, never proof of current acceptance. `tools/bin/test ledger` exits 0 complete, 1 violations.
 */

namespace EdufyTools;

/** Pure current-input decoder. Closed deferrals are refused for discovered files, including before owner execution. */
function decodeTestLedger(array $ledger, array $discovered = []): array
{
    $discovered = array_fill_keys($discovered, true);
    if (($ledger['schema_version'] ?? null) !== 2) {
        throw new \RuntimeException('test ledger: expected schema_version 2');
    }
    $active = $ledger['active'] ?? null;
    if (! is_array($active) || ! in_array($active['schema_version'] ?? null, [1, '1'], true)) {
        throw new \RuntimeException('test ledger: active test dispositions missing or invalid');
    }
    $obligations = $active['obligations'] ?? null;
    if (! is_array($obligations)) {
        throw new \RuntimeException('test ledger: invalid obligations');
    }
    foreach ($obligations as $id => $obligation) {
        if (! is_string($id) || trim($id) === '' || ! is_array($obligation) || ! is_bool($obligation['deferral_allowed'] ?? null)) {
            throw new \RuntimeException('test ledger: invalid obligation');
        }
    }
    if (! is_array($active['files'] ?? null) || ! array_is_list($active['files'])
        || ! is_array($active['dependency_scan_exempt_files'] ?? null) || ! array_is_list($active['dependency_scan_exempt_files'])) {
        throw new \RuntimeException('test ledger: invalid active file lists');
    }
    $files = [];
    foreach ($active['files'] as $row) {
        $file = is_array($row) ? ($row['file'] ?? null) : null;
        if (! is_string($file) || $file === '' || str_starts_with($file, '/')
            || preg_match('#(?:^|/)\.{1,2}(?:/|$)|//|\x00#', $file) === 1) {
            throw new \RuntimeException('test ledger: invalid test disposition path');
        }
        if (isset($files[$file])) {
            throw new \RuntimeException('test ledger: duplicate test disposition '.$file);
        }
        $status = $row['status'] ?? null;
        if (! is_string($status)) {
            throw new \RuntimeException($file.': no ledger status');
        }
        if (str_starts_with($status, 'pending:')) {
            $id = substr($status, 8);
            if (! isset($obligations[$id])) {
                throw new \RuntimeException($file.': unknown obligation '.$id);
            }
            if (isset($discovered[$file]) && ! $obligations[$id]['deferral_allowed']) {
                throw new \RuntimeException($file.': pending on closed obligation '.$id);
            }
        } elseif (str_starts_with($status, 'replaced_by:') || str_starts_with($status, 'obsolete:')) {
            if (trim(explode(':', $status, 2)[1]) === '') {
                throw new \RuntimeException('Historical test disposition requires a target or requirement: '.$file);
            }
        } elseif (! in_array($status, ['moved', 'removed', 'passed'], true)) {
            throw new \RuntimeException($file.": unknown status '{$status}'");
        }
        if (! is_array($row['runner_results'] ?? null) || ! array_is_list($row['runner_results'])
            || count(array_filter($row['runner_results'], 'is_array')) !== count($row['runner_results'])
            || ! is_bool($row['dependency_scan_exempt'] ?? null)
            || ! array_key_exists('original_sha256', $row)
            || ($row['original_sha256'] !== null && (! is_string($row['original_sha256']) || preg_match('/^[a-f0-9]{64}$/D', $row['original_sha256']) !== 1))) {
            throw new \RuntimeException($file.': invalid test disposition facts');
        }
        $files[$file] = $row;
    }
    $exempt = [];
    foreach ($active['dependency_scan_exempt_files'] as $file) {
        if (! is_string($file) || ! isset($files[$file]) || isset($exempt[$file])) {
            throw new \RuntimeException('test ledger: invalid dependency exemption');
        }
        $exempt[$file] = true;
    }
    foreach ($files as $file => $row) {
        if ($row['dependency_scan_exempt'] !== isset($exempt[$file])) {
            throw new \RuntimeException($file.': inconsistent dependency exemption');
        }
    }
    foreach ($discovered as $file => $_) {
        if (! isset($files[$file])) {
            throw new \RuntimeException($file.': no ledger status');
        }
        if (in_array($files[$file]['status'], ['removed', 'passed'], true)) {
            throw new \RuntimeException($file.": unknown status '{$files[$file]['status']}'");
        }
    }
    ksort($files);
    ksort($obligations);
    ksort($exempt);

    return ['files' => $files, 'obligations' => $obligations, 'dependency_scan_exempt_files' => array_keys($exempt)];
}

/** Explicit migration-fixture decoder only. Production callers must use decodeTestLedger(). */
function decodeLegacyTestLedger(array $ledger): array
{
    if (($ledger['schema_version'] ?? null) !== 1) {
        throw new \RuntimeException('test ledger: migration fixture must have schema_version 1');
    }
    $out = [];
    foreach ($ledger as $section => $value) {
        if (! is_array($value)) {
            continue;
        }
        foreach (array_is_list($value) ? $value : ($value['files'] ?? $value['new_or_changed'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $file = $entry['target'] ?? null;
            if (! is_string($file) || ! str_ends_with($file, '.php')) {
                $file = $entry['file'] ?? null;
            }
            if (is_string($file) && isset($entry['status'])) {
                $out[$file] = ['status' => (string) $entry['status'], 'section' => (string) $section, 'note' => (string) ($entry['note'] ?? '')];
            }
        }
    }
    ksort($out);

    return $out;
}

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
        if ($status === null) {
            throw new \RuntimeException($file.': no ledger status');
        }
        if (str_starts_with($status, 'pending:') || $status === 'blocked') {
            $deferred[$file] = $status;
        } elseif ($status !== null && (str_starts_with($status, 'replaced_by:') || str_starts_with($status, 'obsolete:'))) {
            if (trim(explode(':', $status, 2)[1]) === '') {
                throw new \RuntimeException('Historical test disposition requires a target or requirement: '.$file);
            }
            $excluded[$file] = $status;
        } elseif ($status === 'moved') {
            $files[] = $file;
        } else {
            throw new \RuntimeException($file.": unknown status '{$status}'");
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
    $violations = [];
    $counts = [];
    try {
        $statuses = decodeTestLedger(readJson(root().'/'.LEDGER), legacyTestFiles())['files'];
    } catch (\RuntimeException $error) {
        $statuses = [];
        $violations[] = $error->getMessage();
    }
    foreach (legacyTestFiles() as $file) {
        $status = $statuses[$file]['status'] ?? null;
        $kind = $status === null ? 'missing' : explode(':', $status, 2)[0];
        $counts[$kind] = ($counts[$kind] ?? 0) + 1;
        $problem = match (true) {
            $status === null => 'no ledger status',
            $status === 'moved' => str_starts_with($file, 'modules/') && $statuses[$file]['runner_results'] === [] ? 'moved module test without a runner result' : null,
            str_starts_with($status, 'pending:'), str_starts_with($status, 'replaced_by:'), str_starts_with($status, 'obsolete:') => null,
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
