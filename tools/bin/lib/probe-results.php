<?php

declare(strict_types=1);

namespace EdufyTools\Probe;

use RuntimeException;

/** Actual per-file JUnit counts emitted by the canonical local service runner. */
function runnerFiles(string $root, string $service, string $output): array
{
    preg_match_all('#^test: result (storage/hybrid/local/l[a-f0-9]{10}/[A-Za-z0-9_]+[.]json)$#m', $output, $matches);
    if ($matches[1] === []) {
        throw new RuntimeException('probe: no canonical JUnit summary; headers or source declarations cannot prove runner counts');
    }
    $files = [];
    foreach (array_unique($matches[1]) as $relative) {
        $path = $root.'/'.$relative;
        if (! is_file($path)) {
            throw new RuntimeException('probe: missing runner summary '.$relative);
        }
        $summary = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (($summary['kind'] ?? null) !== 'module' || ($summary['service'] ?? null) !== $service || ($summary['suite'] ?? null) !== 'integration') {
            throw new RuntimeException('probe: invalid runner summary '.$relative);
        }
        // A deferred/skeleton companion module contributes no runner facts. It must never invalidate
        // another module's actual execution or supply a moved row of its own.
        $status = $summary['status'] ?? null;
        $emptyExit = match ($status) {
            'no-tests' => 3,
            'skeleton' => 0,
            default => null,
        };
        if ($emptyExit !== null && ($summary['exit'] ?? null) === $emptyExit && ($summary['tests'] ?? null) === 0
            && ($summary['files'] ?? []) === []
            && ($summary['passed'] ?? 0) === 0 && ($summary['failed'] ?? 0) === 0
            && ($summary['errors'] ?? 0) === 0 && ($summary['skipped'] ?? 0) === 0) {
            continue;
        }
        if (! is_array($summary['files'] ?? null) || $emptyExit !== null) {
            throw new RuntimeException('probe: invalid runner summary '.$relative);
        }
        foreach ($summary['files'] as $file => $counts) {
            if (! is_string($file) || ! str_starts_with($file, 'modules/'.$service.'/') || ! is_array($counts)) {
                throw new RuntimeException('probe: unexpected file in runner summary '.$relative);
            }
            foreach (['passed', 'failed', 'errors', 'skipped'] as $kind) {
                if (! isset($counts[$kind]) || ! is_int($counts[$kind]) || $counts[$kind] < 0) {
                    throw new RuntimeException('probe: invalid actual counts for '.$file);
                }
            }
            if (isset($files[$file])) {
                throw new RuntimeException('probe: duplicate runner facts for '.$file);
            }
            $files[$file] = array_intersect_key($counts, array_flip(['passed', 'failed', 'errors', 'skipped']));
        }
    }

    return $files;
}

function green(array $counts): bool
{
    return $counts['passed'] > 0 && $counts['failed'] === 0 && $counts['errors'] === 0 && $counts['skipped'] === 0;
}

/** Replace only requested top-level object sections, including the final section, preserving all outside bytes. */
function ledgerSections(array $data, array $sections, string $text): string
{
    foreach (array_unique($sections) as $key) {
        $head = "\n  ".json_encode($key).': ';
        if (substr_count($text, $head) !== 1) {
            throw new RuntimeException('probe: expected one top-level ledger section '.$key);
        }
        $start = strpos($text, $head) + strlen($head);
        $depth = 0;
        $quoted = false;
        $escaped = false;
        $end = null;
        for ($position = $start, $length = strlen($text); $position < $length; $position++) {
            $character = $text[$position];
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === '"') {
                    $quoted = false;
                }

                continue;
            }
            if ($character === '"') {
                $quoted = true;
            } elseif ($character === '{' || $character === '[') {
                $depth++;
            } elseif ($character === '}' || $character === ']') {
                if (--$depth === 0) {
                    $end = $position + 1;
                    break;
                }
            }
        }
        if ($end === null) {
            throw new RuntimeException('probe: unterminated ledger section '.$key);
        }
        $body = json_encode($data[$key], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $body = preg_replace_callback('/^( +)/m', fn (array $match): string => str_repeat(' ', intdiv(strlen($match[1]), 2)), $body);
        $text = substr($text, 0, $start).str_replace("\n", "\n  ", $body).substr($text, $end);
    }
    if (json_decode($text, true, flags: JSON_THROW_ON_ERROR) !== $data) {
        throw new RuntimeException('probe: ledger rewrite changed unexpected data');
    }

    return $text;
}

const VALID_BINDING_MODES = ['live', 'double', 'mixed', 'unavailable'];

function bindingModeSatisfies(string $actual, string $required): bool
{
    return in_array($actual, match ($required) {
        'live' => ['live'],
        'mixed' => ['live', 'mixed'],
        'double' => ['live', 'mixed', 'double'],
        'unavailable' => ['unavailable'],
        default => [],
    }, true);
}

/** @return list<string> */
function bindingEdges(mixed $edges, string $field): array
{
    if (! is_array($edges) || ! array_is_list($edges)) {
        throw new RuntimeException("binding-evidence: {$field} must be a list of strings");
    }
    foreach ($edges as $edge) {
        if (! is_string($edge) || trim($edge) === '') {
            throw new RuntimeException("binding-evidence: {$field} must be a list of non-empty strings");
        }
    }

    return $edges;
}

function validateBindingEvidence(array $receipt, ?string $requiredMode = null, array $requiredLiveEdges = [], ?string $expectedRevision = null): array
{
    $mode = $receipt['binding_mode'] ?? null;
    if (! in_array($mode, VALID_BINDING_MODES, true)) {
        throw new RuntimeException('binding-evidence: missing or invalid binding_mode');
    }
    $synthetic = bindingEdges($receipt['synthetic_edges'] ?? null, 'synthetic_edges');
    $live = bindingEdges(array_key_exists('live_edges', $receipt) ? $receipt['live_edges'] : [], 'live_edges');
    if (($mode === 'mixed' && $synthetic === []) || ($mode === 'live' && $synthetic !== [])) {
        throw new RuntimeException("binding-evidence: invalid synthetic_edges for binding_mode={$mode}");
    }
    if ($requiredMode !== null && ! bindingModeSatisfies($mode, $requiredMode)) {
        throw new RuntimeException("binding-evidence: binding_mode={$mode} does not satisfy required_binding_mode={$requiredMode}");
    }
    $requiredLiveEdges = bindingEdges($requiredLiveEdges, 'required_live_edges');
    if ($mode === 'mixed' && (array_diff($requiredLiveEdges, $live) !== [] || array_intersect($requiredLiveEdges, $synthetic) !== [])) {
        throw new RuntimeException('binding-evidence: mixed receipt is missing required live edges or claims them as synthetic');
    }
    if (($receipt['status'] ?? null) !== 'passed' || ($receipt['failed'] ?? null) !== 0
        || ($receipt['errors'] ?? null) !== 0 || ($receipt['skipped'] ?? null) !== 0) {
        throw new RuntimeException('binding-evidence: expected passed status and zero failed, errors and skipped counts');
    }
    foreach (['tests', 'passed'] as $field) {
        if (! is_int($receipt[$field] ?? null) || $receipt[$field] < 1) {
            throw new RuntimeException("binding-evidence: expected positive {$field} count");
        }
    }

    $commit = null;
    if ($expectedRevision !== null || array_key_exists('receipt_binding', $receipt)) {
        $binding = $receipt['receipt_binding'] ?? null;
        if (! is_array($binding) || ! array_key_exists('git_commit', $binding)) {
            throw new RuntimeException('binding-evidence: missing or invalid receipt_binding');
        }
        $commit = $binding['git_commit'];
        if (($commit !== null && (! is_string($commit) || preg_match('/\A[0-9a-f]{40}\z/i', $commit) !== 1))
            || ($expectedRevision !== null && $commit !== $expectedRevision)) {
            throw new RuntimeException('binding-evidence: receipt_binding.git_commit must match the expected revision');
        }
        $input = $binding['input_digest_sha256'] ?? null;
        $junit = $binding['junit_sha256'] ?? null;
        if (! is_string($input) || preg_match('/\A[0-9a-f]{64}\z/i', $input) !== 1) {
            throw new RuntimeException('binding-evidence: invalid receipt_binding.input_digest_sha256');
        }
        if (($junit !== null || isset($receipt['raw_report']) || ($binding['derived_by'] ?? null) === 'tools/bin/test')
            && (! is_string($junit) || preg_match('/\A[0-9a-f]{64}\z/i', $junit) !== 1)) {
            throw new RuntimeException('binding-evidence: invalid receipt_binding.junit_sha256');
        }
        if (isset($receipt['raw_report']) && ($receipt['raw_report']['sha256'] ?? null) !== $junit) {
            throw new RuntimeException('binding-evidence: JUnit digest differs from the raw report');
        }
    }

    return ['binding_mode' => $mode, 'synthetic_edges' => $synthetic, 'live_edges' => $live, 'git_commit' => $commit];
}

/** Validate embedded or already loaded scenario receipts from a retained acceptance run. */
function verifyAcceptanceReceipt(array $acceptanceReceipt, array $inventory, string $expectedRevision): array
{
    if (preg_match('/\A[0-9a-f]{40}\z/i', $expectedRevision) !== 1
        || ($acceptanceReceipt['head_sha'] ?? $acceptanceReceipt['git_commit'] ?? null) !== $expectedRevision
        || (array_key_exists('git_commit', $acceptanceReceipt) && $acceptanceReceipt['git_commit'] !== $expectedRevision)
        || (array_key_exists('head_sha', $acceptanceReceipt) && $acceptanceReceipt['head_sha'] !== $expectedRevision)) {
        throw new RuntimeException('binding-evidence: acceptance receipt revision differs from the expected revision');
    }
    if (($acceptanceReceipt['completed'] ?? null) !== true || ($acceptanceReceipt['failed'] ?? null) !== 0
        || ($acceptanceReceipt['exit_code'] ?? null) !== 0 || ($acceptanceReceipt['skipped'] ?? 0) !== 0) {
        throw new RuntimeException('binding-evidence: acceptance run did not complete successfully');
    }

    $verdicts = $acceptanceReceipt['verdicts'] ?? $acceptanceReceipt['scenarios'] ?? null;
    if (! is_array($verdicts) || ! array_is_list($verdicts) || $verdicts === []
        || (isset($acceptanceReceipt['verdicts']) && isset($acceptanceReceipt['scenarios'])
            && $acceptanceReceipt['scenarios'] !== count($verdicts))) {
        throw new RuntimeException('binding-evidence: invalid acceptance scenario verdicts');
    }
    $byScenario = [];
    foreach ($verdicts as $verdict) {
        if (! is_array($verdict)) {
            throw new RuntimeException('binding-evidence: invalid acceptance scenario verdict');
        }
        $contour = $verdict['contour'] ?? null;
        $scenario = $verdict['scenario'] ?? null;
        if (! is_string($contour) || $contour === '' || ! is_string($scenario) || $scenario === ''
            || isset($byScenario[$contour][$scenario])) {
            throw new RuntimeException('binding-evidence: invalid or duplicate acceptance scenario');
        }
        $byScenario[$contour][$scenario] = $verdict;
    }

    $contours = $inventory['contours'] ?? null;
    $hostContours = array_key_exists('host_contours', $inventory) ? $inventory['host_contours'] : [];
    if (! is_array($contours) || ! array_is_list($contours) || $contours === []
        || ! is_array($hostContours) || ! array_is_list($hostContours)) {
        throw new RuntimeException('binding-evidence: empty or invalid acceptance inventory');
    }
    $modes = [];
    foreach (array_merge($contours, $hostContours) as $contour) {
        $id = $contour['contour'] ?? null;
        $scenarios = $contour['scenarios'] ?? null;
        if (! is_string($id) || ! is_array($scenarios) || ! array_is_list($scenarios) || $scenarios === []) {
            throw new RuntimeException('binding-evidence: invalid inventory contour');
        }
        foreach ($scenarios as $scenario) {
            $name = $scenario['scenario'] ?? null;
            $required = $scenario['required_binding_mode'] ?? null;
            if (! is_string($name) || ! in_array($required, VALID_BINDING_MODES, true)) {
                throw new RuntimeException("binding-evidence: invalid scenario or required_binding_mode in contour {$id}");
            }
            $verdict = $byScenario[$id][$name] ?? null;
            if ($verdict === null) {
                throw new RuntimeException("binding-evidence: missing receipt for {$id} {$name}");
            }
            foreach (['selector', 'command', 'disposition'] as $field) {
                if (array_key_exists($field, $verdict) && $verdict[$field] !== ($scenario[$field] ?? null)) {
                    throw new RuntimeException("binding-evidence: {$field} mismatch for {$id} {$name}");
                }
            }
            $receipt = array_key_exists('receipt', $verdict) ? $verdict['receipt'] : $verdict;
            if (! is_array($receipt) || (array_key_exists('status', $verdict) && $verdict['status'] !== 'passed')
                || (array_key_exists('exit_code', $verdict) && $verdict['exit_code'] !== 0)
                || (array_key_exists('skipped', $verdict) && $verdict['skipped'] !== 0)) {
                throw new RuntimeException("binding-evidence: invalid verdict for {$id} {$name}");
            }
            try {
                $field = isset($scenario['command']) ? 'command' : 'selector';
                $expected = $scenario[$field] ?? null;
                if (! is_string($expected) || trim($expected) === '' || ($receipt[$field] ?? null) !== $expected) {
                    throw new RuntimeException("binding-evidence: scenario receipt {$field} mismatch");
                }
                // Retained runs place each receipt next to that verdict's logs, even for repeated commands.
                foreach (['stdout_file', 'stderr_file'] as $log) {
                    if (isset($verdict['receipt_file'], $verdict[$log])
                        && (! is_string($verdict['receipt_file']) || ! is_string($verdict[$log])
                            || dirname($verdict['receipt_file']) !== dirname($verdict[$log]))) {
                        throw new RuntimeException('binding-evidence: scenario receipt is outside its verdict directory');
                    }
                }
                $requiredEdges = bindingEdges(array_key_exists('required_live_edges', $scenario) ? $scenario['required_live_edges'] : [], 'required_live_edges');
                $verified = validateBindingEvidence($receipt, $required, $requiredEdges, $expectedRevision);
            } catch (RuntimeException $error) {
                throw new RuntimeException("{$id} {$name}: ".$error->getMessage(), previous: $error);
            }
            $mode = $verified['binding_mode'];
            $modes[$mode] = ($modes[$mode] ?? 0) + 1;
            unset($byScenario[$id][$name]);
        }
    }
    if (array_sum($modes) !== count($verdicts)) {
        throw new RuntimeException('binding-evidence: acceptance verdicts include scenarios outside the inventory');
    }
    ksort($modes);

    return ['scenarios_verified' => array_sum($modes), 'binding_modes' => $modes];
}

function bindingGitOutput(string $root, string ...$arguments): ?string
{
    $env = array_filter(getenv(), static fn (string $key): bool => ! str_starts_with($key, 'GIT_'), ARRAY_FILTER_USE_KEY);
    $process = proc_open(['git', '-C', $root, ...$arguments],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, $root, $env);
    if (! is_resource($process)) {
        return null;
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return proc_close($process) === 0 && $output !== false ? trim($output) : null;
}

function acceptanceProbeRevision(string $root): string
{
    $commit = bindingGitOutput($root, 'rev-parse', '--verify', 'HEAD');
    if ($commit !== null && preg_match('/\A[0-9a-f]{40}\z/', $commit) === 1) {
        return $commit;
    }
    foreach (['EDUFY_GIT_REVISION', 'GIT_COMMIT'] as $name) {
        $revision = getenv($name);
        if ($revision !== false && preg_match('/\A[0-9a-fA-F]{40}\z/', $revision) === 1) {
            return strtolower($revision);
        }
    }
    throw new RuntimeException('binding-evidence: acceptance probe needs a Git revision');
}

/** Supply the common receipt envelope for legacy, non-JUnit acceptance probes. */
function writeAcceptanceProbeReceipt(string $root, string $probe, string $path): void
{
    $commit = acceptanceProbeRevision($root);
    if ($probe === 'enrollment') {
        $bytes = @file_get_contents($path);
        $receipt = $bytes === false ? null : json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        if (($receipt['schema_version'] ?? null) !== 'edufy.dev-contour.v1'
            || ($receipt['scenario'] ?? null) !== 'enrollment' || ($receipt['status'] ?? null) !== 'passed'
            || ($receipt['checks']['cleaned'] ?? null) !== true) {
            throw new RuntimeException('binding-evidence: enrollment probe did not pass and clean up');
        }
        $receipt['tests'] = 1;
        $receipt['command'] = 'bash tools/bin/dev-contour verify enrollment --out={receipt} && php tools/bin/lib/probe-results.php enrollment {receipt}';
    } elseif ($probe === 'k2-binding') {
        $process = proc_open(['bash', 'tools/tests/k2-binding.sh'], [STDIN, ['pipe', 'w'], STDERR], $pipes, $root);
        if (! is_resource($process)) {
            throw new RuntimeException('binding-evidence: could not start K2 binding probe');
        }
        $bytes = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        fwrite(STDOUT, (string) $bytes);
        if ($exit !== 0 || $bytes === false || preg_match('/^k2-binding: ([1-9][0-9]*) passed, 0 failed$/m', $bytes, $match) !== 1) {
            throw new RuntimeException('binding-evidence: K2 binding probe did not pass');
        }
        $receipt = ['status' => 'passed', 'binding_mode' => 'live', 'synthetic_edges' => [], 'tests' => (int) $match[1]];
        $receipt['command'] = 'php tools/bin/lib/probe-results.php k2-binding {receipt}';
    } else {
        throw new RuntimeException('binding-evidence: unknown acceptance probe');
    }

    $receipt['passed'] = $receipt['tests'];
    $receipt += ['failed' => 0, 'errors' => 0, 'skipped' => 0];
    $receipt['receipt_binding'] = [
        'git_commit' => $commit,
        'dirty_tree' => bindingGitOutput($root, 'status', '--porcelain') !== '',
        'input_digest_sha256' => hash('sha256', $bytes),
        'junit_sha256' => null,
        'derived_by' => $probe === 'enrollment' ? 'tools/bin/dev-contour' : 'tools/tests/k2-binding.sh',
    ];
    validateBindingEvidence($receipt, $probe === 'enrollment' ? 'mixed' : 'live',
        $probe === 'enrollment' ? ['public->school:school.enrollment.activate'] : [], $commit);
    $json = json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($path, $json, LOCK_EX) !== strlen($json)) {
        throw new RuntimeException('binding-evidence: cannot write acceptance probe receipt');
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        if ($argc !== 3) {
            throw new RuntimeException('Usage: php tools/bin/lib/probe-results.php <enrollment|k2-binding> <receipt>');
        }
        writeAcceptanceProbeReceipt(dirname(__DIR__, 3), $argv[1], $argv[2]);
    } catch (\Throwable $error) {
        fwrite(STDERR, $error->getMessage().PHP_EOL);
        exit(1);
    }
}
