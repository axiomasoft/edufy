<?php

declare(strict_types=1);

function readReport(string $path): array
{
    if (! is_file($path) || is_link($path)) {
        throw new RuntimeException("Missing regular file {$path}");
    }
    $value = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($value)) {
        throw new RuntimeException("Invalid JSON report {$path}");
    }

    return $value;
}

/** @return list<string> */
function verifyRun(string $path, array $expected, array &$seenRuns): array
{
    $result = readReport($path);
    foreach ($expected as $key => $value) {
        if (($result[$key] ?? null) !== $value) {
            throw new RuntimeException("Runner {$key} mismatch");
        }
    }
    $id = $result['run_id'] ?? null;
    if (! is_string($id) || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $id) !== 1 || isset($seenRuns[$id])) {
        throw new RuntimeException('Missing, invalid or reused run ID');
    }
    $seenRuns[$id] = true;
    $receipt = readReport($path.'.raw/receipt.json');
    $junit = $path.'.raw/junit.xml';
    if (! is_file($junit) || is_link($junit) || is_link(dirname($junit))) {
        throw new RuntimeException('Missing regular JUnit file');
    }
    $bytes = file_get_contents($junit);
    if ($bytes === false || ($receipt['run_id'] ?? null) !== $id
        || ($receipt['status'] ?? null) !== 'retained' || ($receipt['child_exit'] ?? null) !== 0
        || ($receipt['sha256'] ?? null) !== hash('sha256', $bytes)) {
        throw new RuntimeException('JUnit receipt has mismatched run ID, retention status, child exit or SHA-256');
    }
    $xml = new DOMDocument;
    if (! @$xml->loadXML($bytes, LIBXML_NONET) || $xml->doctype !== null
        || ! in_array($xml->documentElement?->tagName, ['testsuites', 'testsuite'], true)) {
        throw new RuntimeException('Invalid JUnit XML');
    }
    $cases = [];
    foreach ($xml->getElementsByTagName('testcase') as $case) {
        if ($case->getAttribute('name') === '' || (int) $case->getAttribute('assertions') < 1
            || $case->getElementsByTagName('failure')->length || $case->getElementsByTagName('error')->length
            || $case->getElementsByTagName('skipped')->length) {
            throw new RuntimeException('JUnit contains a failing, skipped or empty test');
        }
        $caseId = $case->getAttribute('class').'::'.$case->getAttribute('name');
        if (isset($cases[$caseId])) {
            throw new RuntimeException('JUnit repeats a test case');
        }
        $cases[$caseId] = $case->getAttribute('name');
    }
    if ($cases === [] || ($result['tests'] ?? null) !== count($cases)
        || ($result['passed'] ?? null) !== count($cases) || ($result['status'] ?? null) !== 'passed'
        || ($result['exit'] ?? null) !== 0 || ($result['runner_exit'] ?? null) !== 0) {
        throw new RuntimeException('Runner summary and successful JUnit test count disagree');
    }

    return $cases;
}

function runEvidence(string $path, array $expected, array &$runs, array &$seenRuns, array &$failures, ?string $batch = null): void
{
    try {
        $runs[] = $expected + ['path' => $path, 'batch' => $batch, 'cases' => verifyRun($path, $expected, $seenRuns)];
    } catch (Throwable $error) {
        $failures[] = "{$path}: ".$error->getMessage();
    }
}

try {
    $options = getopt('', ['manifest:', 'junit-dir:', 'out:'], $rest);
    if ($rest !== $argc || count($options) !== 3 || array_filter($options, static fn ($v) => ! is_string($v) || $v === '') !== []) {
        throw new RuntimeException('Usage: --manifest=<file> --junit-dir=<directory> --out=<file>');
    }
    $root = dirname(__DIR__, 2);
    $exampleDir = 'plan/packs-int/examples/manifests';
    $expectedScenarios = [];
    foreach (['e2e' => 24, 'security' => 26] as $kind => $count) {
        for ($n = 1; $n <= $count; $n++) {
            $expectedScenarios[$kind === 'e2e' ? sprintf('E2E-%02d', $n) : 'S'.$n] = $kind;
        }
    }
    $manifest = readReport($options['manifest']);
    $frozen = array_column(readReport("{$root}/{$exampleDir}/packs-int-scenario-manifest.json")['scenarios'], null, 'id');
    $scenarios = [];
    foreach ($manifest['scenarios'] ?? [] as $scenario) {
        $id = $scenario['id'] ?? '';
        if (preg_match('/\AS0([1-9])\z/', $id, $match) === 1) {
            $id = 'S'.$match[1];
        }
        if (! isset($expectedScenarios[$id]) || isset($scenarios[$id])) {
            throw new RuntimeException("Unexpected or duplicate scenario {$id}");
        }
        $canonical = $scenario;
        unset($canonical['check_selectors']);
        $canonical['id'] = $id;
        if ($canonical !== $frozen[$id]) {
            throw new RuntimeException("Scenario {$id} disagrees with the frozen plan");
        }
        $scenarios[$id] = $scenario;
    }

    $runs = $seenRuns = $failures = [];
    $dir = rtrim($options['junit-dir'], '/');
    foreach (['e2e', 'stress'] as $index => $name) {
        $input = "{$exampleDir}/batch-p94-{$name}.json";
        $batchDir = $dir.'/batch-'.($index + 1);
        $expected = readReport("{$root}/{$input}");
        $tuples = [];
        try {
            $batch = readReport($batchDir.'/batch.json');
            $tuples = $batch['tuples'] ?? [];
            if (($batch['status'] ?? null) !== 'passed' || ($batch['exit'] ?? null) !== 0
                || ! array_is_list($tuples) || count($tuples) !== count($expected)
                || count(glob($batchDir.'/tuple-*.json')) !== count($expected)) {
                throw new RuntimeException('Batch status or tuple count disagrees with the frozen batch');
            }
        } catch (Throwable $error) {
            $failures[] = "{$batchDir}/batch.json: ".$error->getMessage();

            continue;
        }
        foreach ($expected as $n => $selection) {
            $tuple = $tuples[$n];
            $resultName = 'tuple-'.($n + 1).'.json';
            if (! is_array($tuple) || array_intersect_key($tuple, $selection) !== $selection || ($tuple['status'] ?? null) !== 'passed'
                || ($tuple['raw_exit'] ?? null) !== 0 || ($tuple['runner_status'] ?? null) !== 'passed'
                || ! is_string($tuple['run_id'] ?? null) || basename($tuple['result'] ?? '') !== $resultName) {
                $failures[] = "{$batchDir}/{$resultName}: invalid batch tuple";

                continue;
            }
            runEvidence("{$batchDir}/{$resultName}", [
                'kind' => 'module', 'target' => $selection['module'], 'service' => $selection['service'],
                'suite' => $selection['suite'], 'run_id' => $tuple['run_id'],
            ], $runs, $seenRuns, $failures, $input);
        }
    }
    foreach (['admin', 'student'] as $service) {
        runEvidence("{$dir}/{$service}-component.json", [
            'kind' => 'service', 'target' => $service, 'service' => $service, 'suite' => 'component',
        ], $runs, $seenRuns, $failures);
    }

    $report = [
        'total_scenarios' => count($expectedScenarios), 'e2e_total' => 24, 'e2e_passed' => 0,
        'security_total' => 26, 'security_passed' => 0, 'zero_test_scenarios' => 0, 'missing_scenarios' => 0,
        'receipts_verified' => count($runs), 'receipt_failures' => count($failures), 'receipt_errors' => $failures,
        'scenarios' => [],
    ];
    foreach ($expectedScenarios as $id => $kind) {
        $scenario = $scenarios[$id] ?? null;
        $matches = $checks = $additional = [];
        if ($scenario !== null) {
            $number = (int) substr($id, $kind === 'e2e' ? strlen('E2E-') : strlen('S'));
            $alias = $kind === 'e2e' ? 'E2E[ _-]?0?'.$number : 'S0?'.$number;
            $pattern = '/(?<![a-z0-9])(?:'.preg_quote($scenario['junit_pattern'], '/').'|'.$alias.')(?![0-9])/i';
            foreach ($runs as $run) {
                foreach ($scenario['additional_suites'] ?? [] as $suite) {
                    if ($run['kind'] === 'service' && $run['service'] === $suite['service'] && $run['suite'] === $suite['suite']) {
                        $additional[$run['service']] = [
                            'receipt' => substr($run['path'], strlen($dir) + 1).'.raw/receipt.json',
                            'tests_executed' => count($run['cases']),
                        ];
                    }
                }
                if ($run['batch'] !== $scenario['batch']) {
                    continue;
                }
                foreach ($run['cases'] as $caseId => $case) {
                    $evidence = ['test' => $case, 'receipt' => substr($run['path'], strlen($dir) + 1).'.raw/receipt.json'];
                    foreach ($scenario['targets'] as $target) {
                        if ($run['kind'] === 'module' && $run['service'] === $target['service']
                            && $run['target'] === $target['module'] && $run['suite'] === $target['suite']
                            && preg_match($pattern, $case) === 1) {
                            $matches[$caseId] = $evidence;
                        }
                    }
                    foreach ($scenario['check_selectors'] ?? [] as $check => $selector) {
                        if ($run['service'] === $selector['service'] && $run['target'] === $selector['module']
                            && ($case === $selector['test'] || $case === '__pest_evaluable_'.str_replace(' ', '_', $selector['test']))) {
                            $checks[$check] = $matches[$caseId] = $evidence;
                        }
                    }
                }
            }
        }
        $required = match ($id) {
            'E2E-24' => ['live_aicore_commerce_dispatch'],
            'S26' => ['live_egress_and_cross_school_guard'],
            default => $scenario['required_checks'] ?? [],
        };
        $missingChecks = array_values(array_diff($required, array_keys($checks)));
        $passed = $scenario !== null && count($matches) >= $scenario['min_tests'] && $missingChecks === []
            && count($additional) === count($scenario['additional_suites'] ?? []);
        $report['missing_scenarios'] += (int) ($scenario === null || $matches === []);
        $report['zero_test_scenarios'] += (int) ($matches === []);
        $report[$kind.'_passed'] += (int) $passed;
        $report['scenarios'][] = [
            'id' => $id, 'tests_executed' => count($matches), 'passed' => $passed,
            'tests' => array_values($matches), 'checks' => $checks, 'missing_checks' => $missingChecks,
            'additional_receipts' => $additional,
        ];
    }

    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($options['out'], $json, LOCK_EX) !== strlen($json)) {
        throw new RuntimeException('Could not write matrix report');
    }
    if ($failures !== [] || $report['e2e_passed'] !== 24 || $report['security_passed'] !== 26) {
        throw new RuntimeException("Qualification matrix incomplete; see {$options['out']}");
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Matrix: '.$error->getMessage()."\n");
    exit(1);
}
